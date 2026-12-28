<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * Data of the conferences: the entry (xsa_pr_entry), its students taken
 * from Verwaltung › Klassenstammdaten (xsa_pr_student) and the level per
 * student and subject (xsa_pr_value).
 */
final class PrRepository
{
    private const ENTRY = 'xsa_pr_entry';
    private const STUDENTS = 'xsa_pr_student';
    private const VALUES = 'xsa_pr_value';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): ?PrEntry
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::ENTRY . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        if (!$row) {
            return null;
        }
        $subjects = json_decode((string) ($row['subjects_json'] ?? ''), true);
        return new PrEntry(
            $entryId,
            ($row['conference_date'] ?? '') !== '' ? (string) $row['conference_date'] : null,
            (string) ($row['letter_date'] ?? ''),
            is_array($subjects) ? array_values(array_map('strval', $subjects)) : [],
            (int) $row['created_by'],
            (int) $row['sent_at'],
            (int) $row['last_change'],
            (int) ($row['signer_id'] ?? 0)
        );
    }

    public function save(PrEntry $entry): void
    {
        $this->db->replace(self::ENTRY, ['entry_id' => ['integer', $entry->entryId]], [
            'conference_date' => ['text', $entry->conferenceDate],
            'letter_date' => ['text', $entry->letterDate],
            'subjects_json' => ['clob', (string) json_encode(array_values($entry->subjects), JSON_UNESCAPED_UNICODE)],
            'created_by' => ['integer', $entry->createdBy],
            'sent_at' => ['integer', $entry->sentAt],
            'last_change' => ['integer', time()],
            'signer_id' => ['integer', $entry->signerId],
        ]);
    }

    /** @return list<int> entry ids whose conference is older than $days days (for the retention) */
    public function olderThan(int $days): array
    {
        $limit = date('Y-m-d', time() - $days * 86400);
        $set = $this->db->queryF(
            'SELECT entry_id FROM ' . self::ENTRY . ' WHERE conference_date IS NOT NULL AND conference_date <> %s AND conference_date < %s',
            ['text', 'text'],
            ['', $limit]
        );
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['entry_id'];
        }
        return $ids;
    }

    public function delete(int $entryId): void
    {
        foreach ([self::VALUES, self::STUDENTS, self::ENTRY] as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }

    // ---------------------------------------------------------------------
    // Students
    // ---------------------------------------------------------------------

    /**
     * The students (hidden ones only with $all: archived or no longer in
     * Klassenstammdaten), sorted by name.
     *
     * @return list<array{id: int, key: string, last_name: string, first_name: string, active: bool, adult: ?bool, returned: string, correction: array<string, string>}>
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
            $correction = json_decode((string) ($row['correction_json'] ?? ''), true);
            $adult = (int) ($row['adult'] ?? -1);
            $list[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['student_key'],
                'last_name' => (string) ($row['last_name'] ?? ''),
                'first_name' => (string) ($row['first_name'] ?? ''),
                'active' => (int) ($row['active'] ?? 1) === 1,
                'adult' => $adult < 0 ? null : $adult === 1,
                'returned' => (string) ($row['returned_at'] ?? ''),
                'correction' => is_array($correction) ? array_map('strval', $correction) : [],
            ];
        }
        usort($list, static fn(array $a, array $b): int => strcoll(
            mb_strtolower($a['last_name'] . ' ' . $a['first_name']),
            mb_strtolower($b['last_name'] . ' ' . $b['first_name'])
        ));
        return $list;
    }

    /**
     * The students follow the class master data: new ones are added, names
     * updated, the others hidden (their levels stay). Only real changes are written.
     *
     * @param array<string, array{last_name: string, first_name: string}> $students key => names
     */
    public function syncStudents(int $entryId, array $students): void
    {
        $known = [];
        foreach ($this->students($entryId, true) as $s) {
            $known[$s['key']] = $s;
        }
        foreach ($students as $key => $names) {
            $last = mb_substr($names['last_name'], 0, 100);
            $first = mb_substr($names['first_name'], 0, 100);
            $s = $known[(string) $key] ?? null;
            if ($s === null) {
                $this->db->insert(self::STUDENTS, [
                    'id' => ['integer', (int) $this->db->nextId(self::STUDENTS)],
                    'entry_id' => ['integer', $entryId],
                    'student_key' => ['text', mb_substr((string) $key, 0, 120)],
                    'last_name' => ['text', $last],
                    'first_name' => ['text', $first],
                    'active' => ['integer', 1],
                    'adult' => ['integer', -1],
                ]);
                continue;
            }
            if ($s['last_name'] !== $last || $s['first_name'] !== $first || !$s['active']) {
                $this->db->update(self::STUDENTS, [
                    'last_name' => ['text', $last],
                    'first_name' => ['text', $first],
                    'active' => ['integer', 1],
                ], ['id' => ['integer', $s['id']]]);
            }
        }
        foreach ($known as $key => $s) {
            if ($s['active'] && !isset($students[$key])) {
                $this->db->update(self::STUDENTS, ['active' => ['integer', 0]], ['id' => ['integer', $s['id']]]);
            }
        }
    }

    public function setAdult(int $entryId, int $studentId, ?bool $adult): void
    {
        $this->db->update(self::STUDENTS, ['adult' => ['integer', $adult === null ? -1 : ($adult ? 1 : 0)]], [
            'id' => ['integer', $studentId],
            'entry_id' => ['integer', $entryId],
        ]);
    }

    /** "Rückmeldung erhalten": the date (Y-m-d) or '' for none. */
    public function setReturned(int $entryId, int $studentId, string $date): void
    {
        $this->db->update(self::STUDENTS, ['returned_at' => ['text', $date !== '' ? $date : null]], [
            'id' => ['integer', $studentId],
            'entry_id' => ['integer', $entryId],
        ]);
    }

    /** @param array<string, string> $correction field => value ("Angaben im Brief ändern") */
    public function setCorrection(int $entryId, int $studentId, array $correction): void
    {
        $this->db->update(self::STUDENTS, ['correction_json' => ['clob', $correction === [] ? null : (string) json_encode($correction, JSON_UNESCAPED_UNICODE)]], [
            'id' => ['integer', $studentId],
            'entry_id' => ['integer', $entryId],
        ]);
    }

    // ---------------------------------------------------------------------
    // Levels
    // ---------------------------------------------------------------------

    /** @return array<int, array<string, string>> student id => subject => code */
    public function values(int $entryId): array
    {
        $set = $this->db->queryF('SELECT student_id, subject, code FROM ' . self::VALUES . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $values = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $values[(int) $row['student_id']][(string) $row['subject']] = (string) $row['code'];
        }
        return $values;
    }

    /** An empty code removes the level. */
    public function setValue(int $entryId, int $studentId, string $subject, string $code): void
    {
        $where = 'entry_id = %s AND student_id = %s AND subject = %s';
        $this->db->manipulateF('DELETE FROM ' . self::VALUES . ' WHERE ' . $where, ['integer', 'integer', 'text'], [$entryId, $studentId, $subject]);
        if ($code !== '') {
            $this->db->insert(self::VALUES, [
                'entry_id' => ['integer', $entryId],
                'student_id' => ['integer', $studentId],
                'subject' => ['text', mb_substr($subject, 0, 100)],
                'code' => ['text', mb_substr($code, 0, 10)],
            ]);
        }
    }
}
