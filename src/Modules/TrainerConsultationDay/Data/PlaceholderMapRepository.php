<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Letters\XmlTemplate;

/**
 * Saved field mapping of an entry (xsa_tcd_ph_map): placeholder => column
 * name ('' = explicitly none) and the grouping column (row with the key
 * PlaceholderMapping::GROUP).
 */
final class PlaceholderMapRepository
{
    private const TABLE = 'xsa_tcd_ph_map';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array{map: array<string, string>, group: ?string} map: placeholder key => column name */
    public function get(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT ph_key, column_name FROM ' . self::TABLE . ' WHERE entry_id = %s',
            ['integer'],
            [$entryId]
        );
        $map = [];
        $group = null;
        while ($row = $this->db->fetchAssoc($set)) {
            if ($row['ph_key'] === PlaceholderMapping::GROUP) {
                $group = (string) $row['column_name'] !== '' ? (string) $row['column_name'] : null;
            } else {
                $map[(string) $row['ph_key']] = (string) ($row['column_name'] ?? '');
            }
        }
        return ['map' => $map, 'group' => $group];
    }

    /**
     * Saves the mapping of the given placeholders; other saved placeholders
     * (e.g. of another template) are kept.
     *
     * @param array<string, string> $map placeholder name or key => column name ('' = none)
     */
    public function save(int $entryId, array $map, ?string $group): void
    {
        foreach ($map as $placeholder => $column) {
            $this->put($entryId, XmlTemplate::key((string) $placeholder), $column);
        }
        $this->put($entryId, PlaceholderMapping::GROUP, $group ?? '');
    }

    /** Replaces the whole mapping (e.g. from a pattern). @param array<string, string> $map key => column */
    public function replace(int $entryId, array $map, ?string $group): void
    {
        $this->delete($entryId);
        $this->save($entryId, $map, $group);
    }

    public function delete(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    public function copy(int $fromEntryId, int $toEntryId): void
    {
        $this->delete($toEntryId);
        $this->db->manipulateF(
            'INSERT INTO ' . self::TABLE . ' (entry_id, ph_key, column_name) '
            . 'SELECT %s, ph_key, column_name FROM ' . self::TABLE . ' WHERE entry_id = %s',
            ['integer', 'integer'],
            [$toEntryId, $fromEntryId]
        );
    }

    /**
     * Saved mapping in the form of a pattern ("ph:<key>" => column,
     * "@group" => column), see MappingPattern.
     *
     * @param array{map: array<string, string>, group: ?string} $saved
     * @return array<string, string>
     */
    public static function toPatternMap(array $saved): array
    {
        $map = [];
        foreach ($saved['map'] as $key => $column) {
            $map['ph:' . $key] = $column;
        }
        $map[PlaceholderMapping::GROUP] = $saved['group'] ?? '';
        return $map;
    }

    /** @return array{map: array<string, string>, group: ?string} */
    public static function fromPatternMap(array $map): array
    {
        $result = ['map' => [], 'group' => null];
        foreach ($map as $key => $column) {
            if ($key === PlaceholderMapping::GROUP) {
                $result['group'] = (string) $column !== '' ? (string) $column : null;
            } elseif (str_starts_with((string) $key, 'ph:')) {
                $result['map'][substr((string) $key, 3)] = (string) $column;
            }
        }
        return $result;
    }

    /**
     * Number of entries per mapping hash (see MappingPattern), to show how
     * often a pattern is used.
     *
     * @return array<string, int>
     */
    public function countByHash(): array
    {
        $set = $this->db->query('SELECT DISTINCT entry_id FROM ' . self::TABLE);
        $counts = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $hash = MappingPattern::hashOf(self::toPatternMap($this->get((int) $row['entry_id'])));
            $counts[$hash] = ($counts[$hash] ?? 0) + 1;
        }
        return $counts;
    }

    private function put(int $entryId, string $key, string $column): void
    {
        if ($key === '') {
            return;
        }
        $this->db->replace(
            self::TABLE,
            ['entry_id' => ['integer', $entryId], 'ph_key' => ['text', mb_substr($key, 0, 100)]],
            ['column_name' => ['text', mb_substr($column, 0, 255)]]
        );
    }
}
