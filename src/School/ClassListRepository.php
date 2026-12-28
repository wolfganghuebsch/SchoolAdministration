<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * The central class lists of one School Administration object
 * (Verwaltung › Klassenlisten). A new upload adds and updates students,
 * never removes one: students missing in the last file are marked
 * ("in_last" 0) and archived by hand. Data of a student: header text =>
 * value, as in the file.
 */
final class ClassListRepository
{
    public const CLASSES = 'xsa_school_class';
    public const STUDENTS = 'xsa_school_student';

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** @return list<array{id: int, title: string, updated: int, students: int, archived: int, missing: int}> sorted by title */
    public function classes(): array
    {
        $set = $this->db->queryF(
            'SELECT c.id, c.title, c.updated,'
            . ' SUM(CASE WHEN s.id IS NOT NULL AND s.archived = 0 THEN 1 ELSE 0 END) students,'
            . ' SUM(CASE WHEN s.archived = 1 THEN 1 ELSE 0 END) archived,'
            . ' SUM(CASE WHEN s.archived = 0 AND s.in_last = 0 THEN 1 ELSE 0 END) missing'
            . ' FROM ' . self::CLASSES . ' c LEFT JOIN ' . self::STUDENTS . ' s ON s.class_id = c.id'
            . ' WHERE c.obj_id = %s GROUP BY c.id, c.title, c.updated',
            ['integer'],
            [$this->objId]
        );
        $classes = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $classes[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'updated' => (int) $row['updated'],
                'students' => (int) $row['students'],
                'archived' => (int) $row['archived'],
                'missing' => (int) $row['missing'],
            ];
        }
        usort($classes, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
        return $classes;
    }

    /** @return array{id: int, title: string, updated: int, profile_id: int}|null only a class of this object */
    public function getClass(int $classId): ?array
    {
        $set = $this->db->queryF(
            'SELECT id, title, updated, profile_id FROM ' . self::CLASSES . ' WHERE id = %s AND obj_id = %s',
            ['integer', 'integer'],
            [$classId, $this->objId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'updated' => (int) $row['updated'],
            'profile_id' => (int) $row['profile_id'],
        ] : null;
    }

    /**
     * The student list of the object (user decision 2026-12-17: one object
     * = one group, 1:n): bound to the object, not to its name. The name is
     * always the object's field "Gruppe (Klasse)" (empty: the title of the
     * object), so renaming it applies everywhere at once. Several lists of
     * an older object: the one with the group's name, else the last updated.
     * Null if nothing was uploaded yet.
     *
     * @return array{id: int, title: string, updated: int, profile_id: int}|null
     */
    public function ownClass(): ?array
    {
        $title = \ilObjSchoolAdministration::lookupClassTitle($this->objId);
        return $title === '' ? null : $this->ownClassFor($title);
    }

    /** @return array{id: int, title: string, updated: int, profile_id: int}|null */
    private function ownClassFor(string $title): ?array
    {
        $classes = $this->classes();
        if ($classes === []) {
            return null;
        }
        $id = $this->findClass($title);
        if ($id === 0) {
            usort($classes, static fn(array $a, array $b): int => $b['updated'] <=> $a['updated']);
            $id = $classes[0]['id'];
        }
        $class = $this->getClass($id);
        if ($class === null) {
            return null;
        }
        if ($class['title'] !== $title) {
            // keep the stored name in step with the field of the object (only a
            // label); a mere title never overwrites the name of an older list
            if (\ilObjSchoolAdministration::lookupOwnClassTitle($this->objId) !== '') {
                $this->db->update(self::CLASSES, ['title' => ['text', mb_substr($title, 0, 100)]], ['id' => ['integer', $id]]);
            }
            $class['title'] = $title;
        }
        return $class;
    }

    /** Id of the class with this title (case ignored), 0 if there is none. */
    public function findClass(string $title): int
    {
        foreach ($this->classes() as $c) {
            if (mb_strtolower(trim($c['title'])) === mb_strtolower(trim($title))) {
                return $c['id'];
            }
        }
        return 0;
    }

    private function createClass(string $title): int
    {
        $id = (int) $this->db->nextId(self::CLASSES);
        $this->db->insert(self::CLASSES, [
            'id' => ['integer', $id],
            'obj_id' => ['integer', $this->objId],
            'title' => ['text', mb_substr(trim($title), 0, 100)],
            'updated' => ['integer', time()],
        ]);
        return $id;
    }

    /**
     * @return array{known: list<string>, archived: list<string>} student keys of a class
     */
    public function keys(int $classId): array
    {
        $set = $this->db->queryF('SELECT student_key, archived FROM ' . self::STUDENTS . ' WHERE class_id = %s', ['integer'], [$classId]);
        $known = [];
        $archived = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $known[] = (string) $row['student_key'];
            if ((int) $row['archived'] === 1) {
                $archived[] = (string) $row['student_key'];
            }
        }
        return ['known' => $known, 'archived' => $archived];
    }

    /**
     * Takes over the rows of a list into the object's student list (created if needed).
     * New students are added, known ones get the new data (archived stay
     * archived), the others are marked as missing in the last file.
     *
     * @param array<string, array<string, string>> $rows      key => data
     * @param int                                  $profileId format the file was read with (0: usual column names)
     * @return int class id
     */
    public function apply(string $title, array $rows, int $profileId = 0): int
    {
        $classId = $this->ownClassFor($title)['id'] ?? 0;
        if ($classId === 0) {
            $classId = $this->createClass($title);
        }
        $this->db->update(self::CLASSES, ['profile_id' => ['integer', $profileId]], ['id' => ['integer', $classId]]);
        $known = [];
        $set = $this->db->queryF('SELECT id, student_key FROM ' . self::STUDENTS . ' WHERE class_id = %s', ['integer'], [$classId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $known[(string) $row['student_key']] = (int) $row['id'];
        }
        $now = time();
        $manual = $this->manualValues($classId);
        foreach ($rows as $key => $data) {
            if (isset($known[(string) $key])) {
                // values added by hand stay as long as the file has no value for them
                $data += $manual[$known[(string) $key]] ?? [];
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE);
            if (isset($known[(string) $key])) {
                $this->db->update(self::STUDENTS, [
                    'data_json' => ['clob', $json],
                    'in_last' => ['integer', 1],
                    'updated' => ['integer', $now],
                ], ['id' => ['integer', $known[(string) $key]]]);
                continue;
            }
            $this->db->insert(self::STUDENTS, [
                'id' => ['integer', (int) $this->db->nextId(self::STUDENTS)],
                'class_id' => ['integer', $classId],
                'student_key' => ['text', mb_substr((string) $key, 0, 120)],
                'data_json' => ['clob', $json],
                'archived' => ['integer', 0],
                'in_last' => ['integer', 1],
                'updated' => ['integer', $now],
            ]);
        }
        $gone = array_diff_key($known, $rows);
        if ($gone !== []) {
            $this->db->manipulate('UPDATE ' . self::STUDENTS . ' SET in_last = 0 WHERE '
                . $this->db->in('id', array_values($gone), false, 'integer'));
        }
        $this->db->update(self::CLASSES, ['updated' => ['integer', $now]], ['id' => ['integer', $classId]]);
        return $classId;
    }

    /** @return list<array{id: int, key: string, data: array<string, string>, archived: bool, in_last: bool}> */
    public function students(int $classId): array
    {
        if ($this->getClass($classId) === null) {
            return [];
        }
        $set = $this->db->queryF(
            'SELECT id, student_key, data_json, archived, in_last FROM ' . self::STUDENTS . ' WHERE class_id = %s',
            ['integer'],
            [$classId]
        );
        $students = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $students[] = $this->toStudent($row);
        }
        return $students;
    }

    /** @return array{id: int, key: string, data: array<string, string>, archived: bool, in_last: bool}|null */
    public function student(int $classId, int $studentId): ?array
    {
        if ($this->getClass($classId) === null) {
            return null;
        }
        $set = $this->db->queryF(
            'SELECT id, student_key, data_json, archived, in_last FROM ' . self::STUDENTS . ' WHERE class_id = %s AND id = %s',
            ['integer', 'integer'],
            [$classId, $studentId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toStudent($row) : null;
    }

    /** @return array<int, array<string, string>> student id => values added by hand ("@field") */
    private function manualValues(int $classId): array
    {
        $manual = [];
        foreach ($this->students($classId) as $s) {
            foreach ($s['data'] as $column => $value) {
                if (str_starts_with((string) $column, \SchoolAdministration\Modules\Absent\Data\ImportProfile::MANUAL) && $value !== '') {
                    $manual[$s['id']][(string) $column] = $value;
                }
            }
        }
        return $manual;
    }

    /** Changed by hand; the key stays (the student stays the same person). */
    public function saveData(int $classId, int $studentId, array $data): void
    {
        if ($this->student($classId, $studentId) === null) {
            return;
        }
        $this->db->update(self::STUDENTS, [
            'data_json' => ['clob', json_encode($data, JSON_UNESCAPED_UNICODE)],
            'updated' => ['integer', time()],
        ], ['id' => ['integer', $studentId]]);
    }

    /** @param list<int> $ids */
    public function setArchived(int $classId, array $ids, bool $archived): int
    {
        if ($ids === [] || $this->getClass($classId) === null) {
            return 0;
        }
        return (int) $this->db->manipulate('UPDATE ' . self::STUDENTS . ' SET archived = ' . ($archived ? 1 : 0)
            . ' WHERE class_id = ' . $this->db->quote($classId, 'integer') . ' AND ' . $this->db->in('id', $ids, false, 'integer'));
    }

    public function deleteClass(int $classId): void
    {
        if ($this->getClass($classId) === null) {
            return;
        }
        $this->db->manipulateF('DELETE FROM ' . self::STUDENTS . ' WHERE class_id = %s', ['integer'], [$classId]);
        $this->db->manipulateF('DELETE FROM ' . self::CLASSES . ' WHERE id = %s', ['integer'], [$classId]);
    }

    /** Everything of the object (it is deleted). */
    public function deleteAll(): void
    {
        foreach ($this->classes() as $c) {
            $this->deleteClass($c['id']);
        }
    }

    private function toStudent(array $row): array
    {
        $data = json_decode((string) ($row['data_json'] ?? ''), true);
        return [
            'id' => (int) $row['id'],
            'key' => (string) $row['student_key'],
            'data' => is_array($data) ? array_map('strval', $data) : [],
            'archived' => (int) $row['archived'] === 1,
            'in_last' => (int) $row['in_last'] === 1,
        ];
    }
}
