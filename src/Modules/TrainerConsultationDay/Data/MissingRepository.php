<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * Log of missing letter data per entry (xsa_tcd_missing: person hash +
 * field, when it was missing first and when it got a value) and the
 * further columns checked for missing values (xsa_tcd_extra_col).
 */
final class MissingRepository
{
    private const LOG = 'xsa_tcd_missing';
    private const EXTRA = 'xsa_tcd_extra_col';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<string, int> "<person>|<field>" => resolved (0 = still missing) */
    public function log(int $entryId): array
    {
        $set = $this->db->queryF('SELECT person, field, resolved FROM ' . self::LOG . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $log = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $log[$row['person'] . '|' . $row['field']] = (int) $row['resolved'];
        }
        return $log;
    }

    public function add(int $entryId, string $person, string $field): void
    {
        $this->db->replace(
            self::LOG,
            ['entry_id' => ['integer', $entryId], 'person' => ['text', $person], 'field' => ['text', mb_substr($field, 0, 255)]],
            ['created' => ['integer', time()], 'resolved' => ['integer', 0]]
        );
    }

    /** @param int $resolved time it got a value, 0 = missing again */
    public function setResolved(int $entryId, string $person, string $field, int $resolved): void
    {
        $this->db->update(
            self::LOG,
            ['resolved' => ['integer', $resolved]],
            ['entry_id' => ['integer', $entryId], 'person' => ['text', $person], 'field' => ['text', $field]]
        );
    }

    /** @return list<string> */
    public function extraColumns(int $entryId): array
    {
        $set = $this->db->queryF('SELECT col_name FROM ' . self::EXTRA . ' WHERE entry_id = %s ORDER BY col_name', ['integer'], [$entryId]);
        $columns = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $columns[] = (string) $row['col_name'];
        }
        return $columns;
    }

    /** @param list<string> $columns */
    public function saveExtraColumns(int $entryId, array $columns): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::EXTRA . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        foreach (array_unique($columns) as $column) {
            if (trim($column) !== '') {
                $this->db->insert(self::EXTRA, ['entry_id' => ['integer', $entryId], 'col_name' => ['text', mb_substr($column, 0, 255)]]);
            }
        }
    }

    public function copyExtraColumns(int $fromEntryId, int $toEntryId): void
    {
        $this->saveExtraColumns($toEntryId, $this->extraColumns($fromEntryId));
    }

    public function deleteEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::LOG . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $this->db->manipulateF('DELETE FROM ' . self::EXTRA . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
