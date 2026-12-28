<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/**
 * Storage of the grade queries: the query, its students (copy of a class
 * list), the invited teachers (members; in kind "Fächer" with their
 * columns) and the grades (one per student, column and teacher; in kind
 * "Fächer" one per student and column, teacher 0).
 */
final class QueryRepository
{
    public const QUERY = 'xsa_grd_query';
    public const STUDENTS = 'xsa_grd_student';
    public const MEMBERS = 'xsa_grd_member';
    public const VALUES = 'xsa_grd_value';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): ?GradeQuery
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::QUERY . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        if (!$row) {
            return null;
        }
        $scale = json_decode((string) ($row['scale_json'] ?? ''), true);
        $columns = json_decode((string) ($row['columns_json'] ?? ''), true);
        return new GradeQuery(
            $entryId,
            (int) $row['created_by'],
            (string) ($row['class_title'] ?? ''),
            (string) $row['kind'],
            is_array($scale) ? array_values(array_map(static fn($g): array => [(string) ($g[0] ?? ''), (float) ($g[1] ?? 0)], $scale)) : [],
            is_array($columns) ? array_values(array_map(static fn($c): array => [
                'id' => (int) ($c['id'] ?? 0),
                'title' => (string) ($c['title'] ?? ''),
                'weight' => (float) ($c['weight'] ?? 1),
                'usr' => (int) ($c['usr'] ?? 0),
            ], $columns)) : [],
            (bool) $row['others_visible'],
            (bool) $row['show_mean'],
            (bool) $row['weighted'],
            ($row['deadline'] ?? '') !== '' ? (string) $row['deadline'] : null,
            (int) $row['last_activity'],
            (bool) ($row['use_scale'] ?? 1),
            (bool) ($row['notify_complete'] ?? 0),
            (bool) ($row['complete_notified'] ?? 0)
        );
    }

    public function save(GradeQuery $q): void
    {
        $this->db->replace(self::QUERY, ['entry_id' => ['integer', $q->entryId]], [
            'created_by' => ['integer', $q->createdBy],
            'class_title' => ['text', mb_substr($q->classTitle, 0, 100)],
            'kind' => ['text', in_array($q->kind, GradeTemplate::KINDS, true) ? $q->kind : GradeTemplate::KIND_ALL],
            'scale_json' => ['clob', json_encode($q->scale, JSON_UNESCAPED_UNICODE)],
            'columns_json' => ['clob', json_encode($q->columns, JSON_UNESCAPED_UNICODE)],
            'others_visible' => ['integer', (int) $q->othersVisible],
            'show_mean' => ['integer', (int) $q->mean],
            'weighted' => ['integer', (int) $q->weighted],
            'deadline' => ['text', $q->deadline],
            'last_activity' => ['integer', time()],
            'use_scale' => ['integer', (int) $q->useScale],
            'notify_complete' => ['integer', (int) $q->notifyComplete],
            'complete_notified' => ['integer', (int) $q->completeNotified],
        ]);
    }

    // ---------------------------------------------------------------------
    // Students
    // ---------------------------------------------------------------------

    /**
     * The students of the class (hidden ones only with $all: archived or no
     * longer in Klassenstammdaten).
     *
     * @return list<array{id: int, key: string, last_name: string, first_name: string, active: bool}> sorted by name
     */
    public function students(int $entryId, bool $all = false): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::STUDENTS . ' WHERE entry_id = %s' . ($all ? '' : ' AND active = 1'),
            ['integer'],
            [$entryId]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['student_key'],
                'last_name' => (string) ($row['last_name'] ?? ''),
                'first_name' => (string) ($row['first_name'] ?? ''),
                'active' => (int) ($row['active'] ?? 1) === 1,
            ];
        }
        usort($list, static fn(array $a, array $b): int => strcoll(
            mb_strtolower($a['last_name'] . ' ' . $a['first_name']),
            mb_strtolower($b['last_name'] . ' ' . $b['first_name'])
        ));
        return $list;
    }

    /**
     * Takes students over: known keys get the new names, new keys are added.
     * Nobody is removed (grades stay).
     *
     * @param array<string, array{last_name: string, first_name: string}> $students key => names
     * @return int new students
     */
    public function takeStudents(int $entryId, array $students): int
    {
        $known = [];
        foreach ($this->students($entryId, true) as $s) {
            $known[$s['key']] = $s;
        }
        $new = 0;
        foreach ($students as $key => $names) {
            $last = mb_substr($names['last_name'], 0, 100);
            $first = mb_substr($names['first_name'], 0, 100);
            $values = ['last_name' => ['text', $last], 'first_name' => ['text', $first]];
            if (isset($known[(string) $key])) {
                // only a real change is written
                $s = $known[(string) $key];
                if ($s['last_name'] !== $last || $s['first_name'] !== $first) {
                    $this->db->update(self::STUDENTS, $values, ['id' => ['integer', $s['id']]]);
                }
                continue;
            }
            $this->db->insert(self::STUDENTS, $values + [
                'id' => ['integer', (int) $this->db->nextId(self::STUDENTS)],
                'entry_id' => ['integer', $entryId],
                'student_key' => ['text', mb_substr((string) $key, 0, 120)],
            ]);
            $new++;
        }
        return $new;
    }

    /**
     * The students follow the class master data: added and updated; the
     * others are hidden (their grades stay).
     *
     * @param array<string, array{last_name: string, first_name: string}> $students key => names
     */
    public function syncStudents(int $entryId, array $students): void
    {
        $this->takeStudents($entryId, $students);
        foreach ($this->students($entryId, true) as $s) {
            $active = isset($students[$s['key']]);
            if ($active !== $s['active']) {
                $this->db->update(self::STUDENTS, ['active' => ['integer', $active ? 1 : 0]], ['id' => ['integer', $s['id']]]);
            }
        }
    }

    public function removeStudent(int $entryId, int $studentId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::VALUES . ' WHERE entry_id = %s AND student_id = %s', ['integer', 'integer'], [$entryId, $studentId]);
        $this->db->manipulateF('DELETE FROM ' . self::STUDENTS . ' WHERE entry_id = %s AND id = %s', ['integer', 'integer'], [$entryId, $studentId]);
    }

    // ---------------------------------------------------------------------
    // Members (invited teachers)
    // ---------------------------------------------------------------------

    /** @return array<int, list<int>> usr id => column ids (kind "Fächer"; empty in kind "all") */
    public function members(int $entryId): array
    {
        $set = $this->db->queryF('SELECT usr_id, columns_json FROM ' . self::MEMBERS . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $cols = json_decode((string) ($row['columns_json'] ?? ''), true);
            $list[(int) $row['usr_id']] = is_array($cols) ? array_values(array_map('intval', $cols)) : [];
        }
        return $list;
    }

    /**
     * Replaces the list; who stays keeps the time of the invitation.
     *
     * @param array<int, list<int>> $members usr id => column ids
     */
    public function saveMembers(int $entryId, array $members): void
    {
        $invited = $this->invited($entryId);
        $this->db->manipulateF('DELETE FROM ' . self::MEMBERS . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        foreach ($members as $usrId => $columns) {
            $this->db->insert(self::MEMBERS, [
                'entry_id' => ['integer', $entryId],
                'usr_id' => ['integer', (int) $usrId],
                'columns_json' => ['text', json_encode(array_values(array_map('intval', $columns)))],
                'invited' => ['integer', $invited[(int) $usrId] ?? 0],
            ]);
        }
    }

    /** @return array<int, int> usr id => time of the invitation mail (0: not yet) */
    public function invited(int $entryId): array
    {
        $set = $this->db->queryF('SELECT usr_id, invited FROM ' . self::MEMBERS . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['usr_id']] = (int) $row['invited'];
        }
        return $list;
    }

    /** @param list<int> $userIds */
    public function markInvited(int $entryId, array $userIds): void
    {
        foreach ($userIds as $usrId) {
            $this->db->update(self::MEMBERS, ['invited' => ['integer', time()]], [
                'entry_id' => ['integer', $entryId],
                'usr_id' => ['integer', $usrId],
            ]);
        }
    }

    /** Time of the last reminder (automatic or "Jetzt erinnern"), 0: none. */
    public function reminded(int $entryId): int
    {
        $set = $this->db->queryF('SELECT reminded FROM ' . self::QUERY . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? (int) $row['reminded'] : 0;
    }

    /** 0 again when the deadline changes: the automatic reminder comes once more. */
    public function setReminded(int $entryId, int $time): void
    {
        $this->db->update(self::QUERY, ['reminded' => ['integer', $time]], ['entry_id' => ['integer', $entryId]]);
    }

    /**
     * Invited teachers who have not entered every grade they should
     * (kind "all": every column; else their columns).
     *
     * @return list<int>
     */
    public function missingMembers(GradeQuery $query): array
    {
        return array_keys($this->missingByMember($query));
    }

    /**
     * What is missing per invited teacher: column id => number of empty
     * cells (never a student). Only teachers with something missing.
     *
     * @return array<int, array<int, int>>
     */
    public function missingByMember(GradeQuery $query): array
    {
        return self::countMissing(
            $query,
            array_column($this->students($query->entryId), 'id'),
            $this->members($query->entryId),
            $this->values($query->entryId)
        );
    }

    /**
     * @param list<int>                                   $students
     * @param array<int, list<int>>                       $members usr id => column ids
     * @param array<int, array<int, array<int, string>>> $values  student id => column id => usr id => grade
     * @return array<int, array<int, int>> usr id => column id => empty cells
     */
    public static function countMissing(GradeQuery $query, array $students, array $members, array $values): array
    {
        $all = array_map(static fn(array $c): int => $c['id'], $query->columns);
        $missing = [];
        foreach ($members as $usrId => $columns) {
            $perTeacher = $query->gradesPerTeacher();
            $cols = $perTeacher ? $all : array_values(array_intersect($all, $columns));
            $user = $perTeacher ? $usrId : 0;
            foreach ($cols as $colId) {
                foreach ($students as $studentId) {
                    if (!isset($values[$studentId][$colId][$user])) {
                        $missing[$usrId][$colId] = ($missing[$usrId][$colId] ?? 0) + 1;
                    }
                }
            }
        }
        return $missing;
    }

    /**
     * What is open for who manages the query. Nobody can invite herself, so
     * the creator and the person looking never count as "not invited".
     *
     * @param array<int, int>             $invited usr id => time (0: not yet)
     * @param array<int, array<int, int>> $missing see countMissing()
     * @return array{not_invited: int, own: int, others: int} own: only without an invitation (else she has a line with the date)
     */
    public static function openFor(int $userId, int $createdBy, array $invited, array $missing): array
    {
        $open = ['not_invited' => 0, 'own' => 0, 'others' => 0];
        foreach ($invited as $usrId => $time) {
            if ($time === 0 && $usrId !== $userId && $usrId !== $createdBy) {
                $open['not_invited']++;
            }
        }
        foreach ($missing as $usrId => $columns) {
            $isInvited = ($invited[$usrId] ?? 0) > 0;
            if ($usrId === $userId) {
                $open['own'] += $isInvited ? 0 : array_sum($columns);
            } elseif ($isInvited || $usrId === $createdBy) {
                $open['others'] += array_sum($columns);
            }
        }
        return $open;
    }

    /** @return list<int> entries whose automatic reminder is due today (deadline minus days, not reminded since) */
    public function dueReminders(int $remindDays, string $today): array
    {
        $from = $today;
        $to = date('Y-m-d', (int) strtotime($today . ' +' . max(0, $remindDays) . ' days'));
        $set = $this->db->queryF(
            'SELECT entry_id, deadline, reminded FROM ' . self::QUERY . ' WHERE deadline >= %s AND deadline <= %s',
            ['text', 'text'],
            [$from, $to]
        );
        $due = [];
        $windowStart = static fn(string $deadline): int => (int) strtotime($deadline . ' -' . max(0, $remindDays) . ' days');
        while ($row = $this->db->fetchAssoc($set)) {
            // reminded before the window began (e.g. "Jetzt erinnern" weeks ago): once more
            if ((int) $row['reminded'] < $windowStart((string) $row['deadline'])) {
                $due[] = (int) $row['entry_id'];
            }
        }
        return $due;
    }

    /**
     * Entries to delete: deadline (else last activity) longer ago than the
     * period.
     *
     * @return list<int>
     */
    public function dueForDeletion(int $keepDays, ?int $now = null): array
    {
        $now ??= time();
        $limit = $now - max(1, $keepDays) * 86400;
        $set = $this->db->query('SELECT entry_id, deadline, last_activity FROM ' . self::QUERY);
        $due = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $deadline = (string) ($row['deadline'] ?? '');
            $time = $deadline !== '' ? (int) strtotime($deadline . ' 23:59:59') : (int) $row['last_activity'];
            if ($time > 0 && $time < $limit) {
                $due[] = (int) $row['entry_id'];
            }
        }
        return $due;
    }

    // ---------------------------------------------------------------------
    // Grades
    // ---------------------------------------------------------------------

    /** @return array<int, array<int, array<int, string>>> student id => column id => usr id => grade */
    public function values(int $entryId): array
    {
        $set = $this->db->queryF('SELECT student_id, col_id, usr_id, grade FROM ' . self::VALUES . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $values = [];
        while ($row = $this->db->fetchAssoc($set)) {
            if ((string) $row['grade'] !== '') {
                $values[(int) $row['student_id']][(int) $row['col_id']][(int) $row['usr_id']] = (string) $row['grade'];
            }
        }
        return $values;
    }

    /** An empty grade deletes the cell. */
    public function setValue(int $entryId, int $studentId, int $colId, int $usrId, string $grade): void
    {
        $key = [
            'entry_id' => ['integer', $entryId],
            'student_id' => ['integer', $studentId],
            'col_id' => ['integer', $colId],
            'usr_id' => ['integer', $usrId],
        ];
        if ($grade === '') {
            $this->db->manipulateF(
                'DELETE FROM ' . self::VALUES . ' WHERE entry_id = %s AND student_id = %s AND col_id = %s AND usr_id = %s',
                ['integer', 'integer', 'integer', 'integer'],
                [$entryId, $studentId, $colId, $usrId]
            );
            return;
        }
        $this->db->replace(self::VALUES, $key, [
            'grade' => ['text', mb_substr($grade, 0, 20)],
            'updated' => ['integer', time()],
        ]);
    }

    public function touch(int $entryId): void
    {
        $this->db->update(self::QUERY, ['last_activity' => ['integer', time()]], ['entry_id' => ['integer', $entryId]]);
    }

    /** Everything of an entry (it is deleted). */
    public function delete(int $entryId): void
    {
        foreach ([self::VALUES, self::MEMBERS, self::STUDENTS, self::QUERY] as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }
}
