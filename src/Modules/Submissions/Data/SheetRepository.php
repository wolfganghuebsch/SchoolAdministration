<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

/**
 * Sheets given by the administration (Modules › Abgaben › Zettel), e.g.
 * the form for the parents' evening: title + file in the resource
 * storage. A submission gets a COPY, so a later change here never changes
 * what was sent.
 */
final class SheetRepository
{
    /** File types of a sheet (upload and ILIAS file). */
    public const EXTENSIONS = ['pdf', 'docx', 'doc', 'odt', 'jpg', 'jpeg', 'png'];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public static function allowed(string $fileName): bool
    {
        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /** @return list<array{id: int, title: string, file_rid: string}> sorted by title */
    public function all(): array
    {
        $set = $this->db->query('SELECT * FROM xsa_sbm_sheet ORDER BY title');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'file_rid' => (string) ($row['file_rid'] ?? '')];
        }
        return $list;
    }

    /** @return array{id: int, title: string, file_rid: string}|null */
    public function get(int $id): ?array
    {
        foreach ($this->all() as $sheet) {
            if ($sheet['id'] === $id) {
                return $sheet;
            }
        }
        return null;
    }

    public function save(int $id, string $title, string $rid): int
    {
        if ($id > 0) {
            $this->db->update('xsa_sbm_sheet', ['title' => ['text', mb_substr($title, 0, 200)], 'file_rid' => ['text', $rid]], ['id' => ['integer', $id]]);
            return $id;
        }
        $id = $this->db->nextId('xsa_sbm_sheet');
        $this->db->insert('xsa_sbm_sheet', ['id' => ['integer', $id], 'title' => ['text', mb_substr($title, 0, 200)], 'file_rid' => ['text', $rid]]);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_sbm_sheet WHERE id = %s', ['integer'], [$id]);
    }
}
