<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Students of a class (xsa_abs_student). Column "present": 1 = active,
 * 0 = archived by hand (kept with its cases, data still updated by new
 * lists).
 */
final class StudentRepository
{
    private const TABLE = 'xsa_abs_student';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * @param array<string, string|null> $map field => column
     * @return list<Student> present ones first, then by name
     */
    public function byClass(int $entryId, array $map): array
    {
        $set = $this->db->queryF('SELECT id, student_key, data_json, present, adult FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $students = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $data = json_decode((string) ($row['data_json'] ?? ''), true);
            $adult = (int) ($row['adult'] ?? -1);
            $students[] = new Student(
                (int) $row['id'],
                (string) $row['student_key'],
                is_array($data) ? array_map('strval', $data) : [],
                $map,
                (bool) $row['present'],
                $adult < 0 ? null : $adult === 1
            );
        }
        usort($students, static fn(Student $a, Student $b): int => [!$a->present, mb_strtolower($a->lastName()), mb_strtolower($a->firstName())]
            <=> [!$b->present, mb_strtolower($b->lastName()), mb_strtolower($b->firstName())]);
        return $students;
    }

    /** "Volljährig" set by the teacher when there is no birth date. */
    public function setAdult(int $entryId, int $studentId, bool $adult): void
    {
        $this->db->update(self::TABLE, ['adult' => ['integer', $adult ? 1 : 0]], [
            'id' => ['integer', $studentId],
            'entry_id' => ['integer', $entryId],
        ]);
    }

    /** Active students (not archived). */
    public function count(int $entryId, bool $archived = false): int
    {
        $set = $this->db->queryF(
            'SELECT COUNT(*) n FROM ' . self::TABLE . ' WHERE entry_id = %s AND present = %s',
            ['integer', 'integer'],
            [$entryId, $archived ? 0 : 1]
        );
        return (int) ($this->db->fetchAssoc($set)['n'] ?? 0);
    }

    /** @param list<int> $ids */
    public function setArchived(int $entryId, array $ids, bool $archived): int
    {
        $done = 0;
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
            $done += $this->db->manipulateF(
                'UPDATE ' . self::TABLE . ' SET present = %s WHERE id = %s AND entry_id = %s',
                ['integer', 'integer', 'integer'],
                [$archived ? 0 : 1, $id, $entryId]
            );
        }
        return $done;
    }

    /**
     * Applies an upload: new rows are added, known ones get the new values
     * (e.g. new last name, phone, e-mail; archived ones stay archived).
     * Nobody is removed.
     *
     * @return array{new: int, changed: int, unchanged: int}
     */
    public function apply(int $entryId, StudentImport $import): array
    {
        $known = [];
        $set = $this->db->queryF('SELECT id, student_key, data_json FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $known[(string) $row['student_key']] = [(int) $row['id'], json_decode((string) ($row['data_json'] ?? ''), true)];
        }
        $now = time();
        $result = ['new' => 0, 'changed' => 0, 'unchanged' => 0];
        foreach ($import->rows as $key => $row) {
            $json = json_encode($row, JSON_UNESCAPED_UNICODE);
            if (isset($known[$key])) {
                [$id, $old] = $known[$key];
                if ($old === $row) {
                    $result['unchanged']++;
                    continue;
                }
                $this->db->update(self::TABLE, ['data_json' => ['clob', $json], 'updated' => ['integer', $now]], ['id' => ['integer', $id]]);
                $result['changed']++;
                continue;
            }
            $this->db->insert(self::TABLE, [
                'id' => ['integer', $this->db->nextId(self::TABLE)],
                'entry_id' => ['integer', $entryId],
                'student_key' => ['text', mb_substr((string) $key, 0, 120)],
                'data_json' => ['clob', $json],
                'present' => ['integer', 1],
                'updated' => ['integer', $now],
            ]);
            $result['new']++;
        }
        return $result;
    }

    /** @return list<string> */
    public function keys(int $entryId): array
    {
        $set = $this->db->queryF('SELECT student_key FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $keys = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $keys[] = (string) $row['student_key'];
        }
        return $keys;
    }

    public function deleteClass(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
