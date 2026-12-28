<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/**
 * Templates of grade queries (table xsa_grd_template): owner 0 = the
 * administration's templates, else a user's own templates.
 */
final class TemplateRepository
{
    public const TABLE = 'xsa_grd_template';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, GradeTemplate> by id, in order of creation */
    public function forOwner(int $ownerId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE owner_id = %s ORDER BY id', ['integer'], [$ownerId]);
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[(int) $row['id']] = $this->toTemplate($row);
        }
        return $all;
    }

    public function get(int $id): ?GradeTemplate
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toTemplate($row) : null;
    }

    public function findByTitle(int $ownerId, string $title): ?GradeTemplate
    {
        foreach ($this->forOwner($ownerId) as $template) {
            if (mb_strtolower($template->title) === mb_strtolower(trim($title))) {
                return $template;
            }
        }
        return null;
    }

    /** Templates using a scale (by title), to warn before the scale is deleted. */
    public function usingScale(int $scaleId): array
    {
        $set = $this->db->queryF('SELECT title FROM ' . self::TABLE . ' WHERE scale_id = %s ORDER BY id', ['integer'], [$scaleId]);
        $titles = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $titles[] = (string) $row['title'];
        }
        return $titles;
    }

    /** Inserts (id 0) or updates; returns the id. */
    public function save(GradeTemplate $t): int
    {
        $values = [
            'owner_id' => ['integer', $t->ownerId],
            'title' => ['text', mb_substr($t->title, 0, 255)],
            'kind' => ['text', in_array($t->kind, GradeTemplate::KINDS, true) ? $t->kind : GradeTemplate::KIND_ALL],
            'scale_id' => ['integer', $t->scaleId],
            'columns_json' => ['clob', (string) json_encode($t->columns, JSON_UNESCAPED_UNICODE)],
            'others_visible' => ['integer', $t->othersVisible ? 1 : 0],
            'show_mean' => ['integer', $t->mean ? 1 : 0],
            'weighted' => ['integer', $t->weighted ? 1 : 0],
        ];
        if ($t->id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $t->id]]);
            return $t->id;
        }
        $id = (int) $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, ['id' => ['integer', $id]] + $values);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }

    private function toTemplate(array $row): GradeTemplate
    {
        $columns = [];
        foreach (json_decode((string) ($row['columns_json'] ?? '[]'), true) ?: [] as $c) {
            if (is_array($c) && isset($c[0])) {
                $columns[] = isset($c[2]) && (int) $c[2] > 0
                    ? [(string) $c[0], (float) ($c[1] ?? 1), (int) $c[2]]
                    : [(string) $c[0], (float) ($c[1] ?? 1)];
            }
        }
        return new GradeTemplate(
            (int) $row['id'],
            (int) $row['owner_id'],
            (string) $row['title'],
            (string) $row['kind'],
            (int) $row['scale_id'],
            $columns,
            (bool) $row['others_visible'],
            (bool) $row['show_mean'],
            (bool) $row['weighted']
        );
    }
}
