<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * Own templates of a user for the next conference (table xsa_pr_own_template):
 * only the title of the entry and the subjects of the class, never teachers,
 * students, levels or dates (user decision 2026-12-16). Only the owner sees them.
 */
final class OwnTemplateRepository
{
    private const TABLE = 'xsa_pr_own_template';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, array{id: int, title: string, entry_title: string, subjects: list<string>}> by id */
    public function forOwner(int $ownerId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE owner_id = %s ORDER BY title', ['integer'], [$ownerId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $subjects = json_decode((string) ($row['subjects_json'] ?? ''), true);
            $list[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'entry_title' => (string) ($row['entry_title'] ?? ''),
                'subjects' => is_array($subjects) ? array_values(array_map('strval', $subjects)) : [],
            ];
        }
        return $list;
    }

    /**
     * Saves under the title; an own template with the same title (case does not matter) is replaced.
     *
     * @param list<string> $subjects
     */
    public function save(int $ownerId, string $title, string $entryTitle, array $subjects): void
    {
        $id = 0;
        foreach ($this->forOwner($ownerId) as $t) {
            if (mb_strtolower($t['title']) === mb_strtolower(trim($title))) {
                $id = $t['id'];
            }
        }
        $values = [
            'owner_id' => ['integer', $ownerId],
            'title' => ['text', mb_substr(trim($title), 0, 255)],
            'entry_title' => ['text', mb_substr(trim($entryTitle), 0, 255)],
            'subjects_json' => ['clob', (string) json_encode(array_values($subjects), JSON_UNESCAPED_UNICODE)],
        ];
        if ($id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $id]]);
            return;
        }
        $this->db->insert(self::TABLE, ['id' => ['integer', (int) $this->db->nextId(self::TABLE)]] + $values);
    }

    public function rename(int $id, string $title): void
    {
        $this->db->update(self::TABLE, ['title' => ['text', mb_substr(trim($title), 0, 255)]], ['id' => ['integer', $id]]);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }
}
