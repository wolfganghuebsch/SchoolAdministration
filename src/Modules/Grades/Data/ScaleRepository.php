<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/** The grade scales of the administration (table xsa_grd_scale). */
final class ScaleRepository
{
    public const TABLE = 'xsa_grd_scale';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, GradeScale> by id, in order of creation */
    public function all(): array
    {
        $set = $this->db->query('SELECT * FROM ' . self::TABLE . ' ORDER BY id');
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[(int) $row['id']] = $this->toScale($row);
        }
        return $all;
    }

    public function get(int $id): ?GradeScale
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toScale($row) : null;
    }

    public function findByTitle(string $title): ?GradeScale
    {
        foreach ($this->all() as $scale) {
            if (mb_strtolower($scale->title) === mb_strtolower(trim($title))) {
                return $scale;
            }
        }
        return null;
    }

    /** Inserts (id 0) or updates; returns the id. */
    public function save(GradeScale $scale): int
    {
        $values = [
            'title' => ['text', mb_substr($scale->title, 0, 255)],
            'grades' => ['clob', (string) json_encode($scale->grades, JSON_UNESCAPED_UNICODE)],
        ];
        if ($scale->id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $scale->id]]);
            return $scale->id;
        }
        $id = (int) $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, ['id' => ['integer', $id]] + $values);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }

    private function toScale(array $row): GradeScale
    {
        $grades = [];
        foreach (json_decode((string) ($row['grades'] ?? '[]'), true) ?: [] as $g) {
            if (is_array($g) && isset($g[0], $g[1])) {
                $grades[] = [(string) $g[0], (float) $g[1]];
            }
        }
        return new GradeScale((int) $row['id'], (string) $row['title'], $grades);
    }
}
