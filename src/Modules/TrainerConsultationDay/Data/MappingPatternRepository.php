<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\StandardField;

/**
 * Field mapping patterns (xsa_map_pattern).
 */
final class MappingPatternRepository
{
    private const TABLE = 'xsa_map_pattern';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<MappingPattern> own and school-wide patterns, the default first */
    public function getVisible(int $userId): array
    {
        return $this->query('WHERE school = 1 OR owner = %s', ['integer'], [$userId]);
    }

    /** @return list<MappingPattern> */
    public function getSchool(): array
    {
        return $this->query('WHERE school = 1', [], []);
    }

    public function get(int $id): ?MappingPattern
    {
        return $this->query('WHERE id = %s', ['integer'], [$id])[0] ?? null;
    }

    /** Visible pattern with the same mapping, null if none. */
    public function findDuplicate(string $hash, int $userId, int $exceptId = 0): ?MappingPattern
    {
        return MappingPattern::findDuplicate($this->getVisible($userId), $hash, $exceptId);
    }

    /** @param array<string, StandardField|string|null> $map */
    public function create(string $title, int $owner, bool $school, array $map): int
    {
        $id = $this->db->nextId(self::TABLE);
        $normalized = MappingPattern::normalize($map);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', $id],
            'title' => ['text', mb_substr($title, 0, 255)],
            'owner' => ['integer', $owner],
            'school' => ['integer', (int) $school],
            'is_default' => ['integer', 0],
            'hash' => ['text', MappingPattern::hashOf($normalized)],
            'map_json' => ['clob', json_encode($normalized, JSON_UNESCAPED_UNICODE)],
            'created' => ['integer', time()],
        ]);
        return $id;
    }

    /** Saves title, school-wide and default (a private pattern is never the default). */
    public function update(MappingPattern $pattern): void
    {
        $this->db->update(self::TABLE, [
            'title' => ['text', mb_substr($pattern->title, 0, 255)],
            'school' => ['integer', (int) $pattern->school],
            'is_default' => ['integer', (int) ($pattern->school && $pattern->isDefault)],
        ], ['id' => ['integer', $pattern->id]]);
    }

    /** @param array<string, StandardField|string|null> $map */
    public function updateMap(int $id, array $map): void
    {
        $normalized = MappingPattern::normalize($map);
        $this->db->update(self::TABLE, [
            'hash' => ['text', MappingPattern::hashOf($normalized)],
            'map_json' => ['clob', json_encode($normalized, JSON_UNESCAPED_UNICODE)],
        ], ['id' => ['integer', $id]]);
    }

    /** Makes a school-wide pattern the only default; null removes the default. */
    public function setDefault(?int $id): void
    {
        $this->db->manipulate('UPDATE ' . self::TABLE . ' SET is_default = 0');
        if ($id !== null) {
            $this->db->manipulateF('UPDATE ' . self::TABLE . ' SET is_default = 1 WHERE id = %s AND school = 1', ['integer'], [$id]);
        }
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }

    /** @return list<MappingPattern> */
    private function query(string $where, array $types, array $values): array
    {
        $set = $this->db->queryF(
            'SELECT id, title, owner, school, is_default, map_json, created FROM ' . self::TABLE . ' ' . $where . ' ORDER BY is_default DESC, title, id',
            $types,
            $values
        );
        $patterns = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $map = json_decode((string) $row['map_json'], true);
            $patterns[] = new MappingPattern(
                (int) $row['id'],
                (string) $row['title'],
                (int) $row['owner'],
                (bool) $row['school'],
                (bool) $row['is_default'],
                is_array($map) ? MappingPattern::normalize($map) : [],
                (int) $row['created']
            );
        }
        return $patterns;
    }
}
