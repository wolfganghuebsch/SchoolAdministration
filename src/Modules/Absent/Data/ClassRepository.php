<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Class data, access list (with the reminder settings per user) and the
 * column mapping chosen by hand per class.
 */
final class ClassRepository
{
    private const CLASS_TABLE = 'xsa_abs_class';
    private const ACCESS = 'xsa_abs_access';
    private const COL_MAP = 'xsa_abs_col_map';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): ?SchoolClass
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::CLASS_TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        if (!is_array($row)) {
            return null;
        }
        $header = json_decode((string) ($row['header_json'] ?? ''), true);
        return new SchoolClass(
            $entryId,
            (int) $row['form_id'],
            (string) ($row['teacher_name'] ?? ''),
            (string) ($row['teacher_initials'] ?? ''),
            (int) $row['created_by'],
            (int) $row['last_activity'],
            is_array($header) ? array_values(array_map('strval', $header)) : []
        );
    }

    /** The class, created on the fly for an entry made before this table existed. */
    public function getOrCreate(int $entryId, int $userId): SchoolClass
    {
        $class = $this->get($entryId);
        if ($class === null) {
            $class = $this->create($entryId, $userId);
            $this->setAccess($entryId, $userId);
        }
        return $class;
    }

    public function create(int $entryId, int $userId): SchoolClass
    {
        $class = new SchoolClass($entryId, 0, '', '', $userId, time());
        $this->save($class);
        return $class;
    }

    public function save(SchoolClass $class): void
    {
        $this->db->replace(self::CLASS_TABLE, ['entry_id' => ['integer', $class->entryId]], [
            'class_name' => ['text', ''],
            'form_id' => ['integer', $class->formId],
            'teacher_name' => ['text', mb_substr($class->teacherName, 0, 255)],
            'teacher_initials' => ['text', mb_substr($class->teacherInitials, 0, 20)],
            'created_by' => ['integer', $class->createdBy],
            'last_activity' => ['integer', $class->lastActivity],
            'header_json' => ['clob', json_encode($class->header, JSON_UNESCAPED_UNICODE)],
        ]);
    }

    public function touch(int $entryId): void
    {
        $this->db->manipulateF('UPDATE ' . self::CLASS_TABLE . ' SET last_activity = %s WHERE entry_id = %s', ['integer', 'integer'], [time(), $entryId]);
    }

    // ---------------------------------------------------------------------
    // Rows of an upload waiting for the column mapping (never longer than
    // until the mapping is saved or a new file comes)
    // ---------------------------------------------------------------------

    /** @param list<array<string, string>>|null $rows */
    public function setPending(int $entryId, ?array $rows): void
    {
        $this->db->update(self::CLASS_TABLE, [
            'pending_json' => ['clob', $rows === null ? null : json_encode($rows, JSON_UNESCAPED_UNICODE)],
        ], ['entry_id' => ['integer', $entryId]]);
    }

    /** @return list<array<string, string>>|null */
    public function getPending(int $entryId): ?array
    {
        $set = $this->db->queryF('SELECT pending_json FROM ' . self::CLASS_TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        $rows = is_array($row) ? json_decode((string) ($row['pending_json'] ?? ''), true) : null;
        return is_array($rows) ? $rows : null;
    }

    // ---------------------------------------------------------------------
    // Access list
    // ---------------------------------------------------------------------

    /** @return array<int, array{reminders: bool, draft_days: int, next_days: int}> usr_id => settings */
    public function access(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::ACCESS . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['usr_id']] = [
                'reminders' => (bool) $row['reminders'],
                'draft_days' => (int) $row['draft_days'],
                'next_days' => (int) $row['next_days'],
            ];
        }
        return $list;
    }

    public function hasAccess(int $entryId, int $userId): bool
    {
        $set = $this->db->queryF(
            'SELECT 1 FROM ' . self::ACCESS . ' WHERE entry_id = %s AND usr_id = %s',
            ['integer', 'integer'],
            [$entryId, $userId]
        );
        return $this->db->fetchAssoc($set) !== null;
    }

    /** Adds a user (or changes the reminder settings); 0 days = default of the administration. */
    public function setAccess(int $entryId, int $userId, bool $reminders = true, int $draftDays = 0, int $nextDays = 0): void
    {
        $this->db->replace(self::ACCESS, [
            'entry_id' => ['integer', $entryId],
            'usr_id' => ['integer', $userId],
        ], [
            'reminders' => ['integer', (int) $reminders],
            'draft_days' => ['integer', max(0, $draftDays)],
            'next_days' => ['integer', max(0, $nextDays)],
        ]);
    }

    public function removeAccess(int $entryId, int $userId): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::ACCESS . ' WHERE entry_id = %s AND usr_id = %s',
            ['integer', 'integer'],
            [$entryId, $userId]
        );
    }

    // ---------------------------------------------------------------------
    // Column mapping chosen by hand
    // ---------------------------------------------------------------------

    /** @return array<string, string> field => column */
    public function columnMap(int $entryId): array
    {
        $set = $this->db->queryF('SELECT field, col_name FROM ' . self::COL_MAP . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $map = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $map[(string) $row['field']] = (string) ($row['col_name'] ?? '');
        }
        return $map;
    }

    /** @param array<string, string|null> $map field => column ('' or null = none) */
    public function saveColumnMap(int $entryId, array $map): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::COL_MAP . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        foreach ($map as $field => $column) {
            if ($column === null || $column === '') {
                continue;
            }
            $this->db->insert(self::COL_MAP, [
                'entry_id' => ['integer', $entryId],
                'field' => ['text', mb_substr((string) $field, 0, 40)],
                'col_name' => ['text', mb_substr($column, 0, 255)],
            ]);
        }
    }

    /** Everything of the class (the students are deleted by StudentRepository). */
    public function delete(int $entryId): void
    {
        foreach ([self::CLASS_TABLE, self::ACCESS, self::COL_MAP] as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }
}
