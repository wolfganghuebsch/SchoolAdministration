<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\FieldMapping;
use SchoolAdministration\Import\StandardField;

/**
 * Internal column roles of an entry (xsa_tcd_entry_map): column name =>
 * standard field (company, class, trainer e-mail, ...). The user does not
 * edit them; they are guessed from the column names and from the
 * placeholders mapped to the columns (PlaceholderMapping::roles()) and
 * used for class groups, recipients and bookings.
 */
final class EntryMappingRepository
{
    private const TABLE = 'xsa_tcd_entry_map';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<string, StandardField|null>|null column key (HeaderCheck::key) => field, null if none saved */
    public function get(int $entryId): ?array
    {
        $set = $this->db->queryF(
            'SELECT column_name, field FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY column_index',
            ['integer'],
            [$entryId]
        );
        $map = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $map[HeaderCheck::key((string) $row['column_name'])] = StandardField::tryFrom((string) $row['field']);
        }
        return $map === [] ? null : $map;
    }

    /** @param list<string> $header */
    public function save(int $entryId, array $header, FieldMapping $mapping): void
    {
        $this->delete($entryId);
        $columns = $mapping->getColumns();
        foreach ($header as $index => $name) {
            $this->db->insert(self::TABLE, [
                'entry_id' => ['integer', $entryId],
                'column_index' => ['integer', $index],
                'column_name' => ['text', mb_substr($name, 0, 255)],
                'field' => ['text', ($columns[$index] ?? null)?->value],
            ]);
        }
    }

    public function delete(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    public function copy(int $fromEntryId, int $toEntryId): void
    {
        $this->delete($toEntryId);
        $this->db->manipulateF(
            'INSERT INTO ' . self::TABLE . ' (entry_id, column_index, column_name, field) '
            . 'SELECT %s, column_index, column_name, field FROM ' . self::TABLE . ' WHERE entry_id = %s',
            ['integer', 'integer'],
            [$toEntryId, $fromEntryId]
        );
    }

    /**
     * Mapping of another entry with the same columns (newest first), to
     * reuse it for a new entry.
     *
     * @param list<string> $header
     */
    public function findByHeader(array $header, int $exceptEntryId): ?FieldMapping
    {
        $set = $this->db->queryF(
            'SELECT DISTINCT entry_id FROM ' . self::TABLE . ' WHERE entry_id <> %s ORDER BY entry_id DESC',
            ['integer'],
            [$exceptEntryId]
        );
        while ($row = $this->db->fetchAssoc($set)) {
            $map = $this->get((int) $row['entry_id']);
            if ($map !== null && HeaderCheck::matches(array_keys($map), array_map([HeaderCheck::class, 'key'], $header))) {
                return self::forHeader($map, $header);
            }
        }
        return null;
    }

    /**
     * Index based mapping of one file from the name based mapping.
     *
     * @param array<string, StandardField|null> $map
     * @param list<string> $header
     */
    public static function forHeader(array $map, array $header): FieldMapping
    {
        $columns = [];
        foreach ($header as $index => $name) {
            $columns[$index] = $map[HeaderCheck::key($name)] ?? null;
        }
        return new FieldMapping($columns);
    }
}
