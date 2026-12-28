<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * School forms of the Absentismus module (e.g. "Berufsfachschule"),
 * independent of the timetable program. Each has two ordered stage lists.
 */
final class SchoolFormRepository
{
    private const TABLE = 'xsa_abs_school_form';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, string> id => title, sorted by title */
    public function all(): array
    {
        $set = $this->db->query('SELECT id, title FROM ' . self::TABLE . ' ORDER BY title, id');
        $forms = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $forms[(int) $row['id']] = (string) $row['title'];
        }
        return $forms;
    }

    public function title(int $id): ?string
    {
        return $this->all()[$id] ?? null;
    }

    /** Export template of the school form (0 = none). */
    public function profileId(int $id): int
    {
        $set = $this->db->queryF('SELECT profile_id FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        return (int) ($this->db->fetchAssoc($set)['profile_id'] ?? 0);
    }

    public function setProfile(int $id, int $profileId): void
    {
        $this->db->update(self::TABLE, ['profile_id' => ['integer', $profileId]], ['id' => ['integer', $id]]);
    }

    /** Grade scale of the programme (Allgemein › Notenskalen; 0 = none). */
    public function scaleId(int $id): int
    {
        $set = $this->db->queryF('SELECT scale_id FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        return (int) ($this->db->fetchAssoc($set)['scale_id'] ?? 0);
    }

    public function setScale(int $id, int $scaleId): void
    {
        $this->db->update(self::TABLE, ['scale_id' => ['integer', $scaleId]], ['id' => ['integer', $id]]);
    }

    /** Full-time or vocational school (School\FullTime). */
    public function kind(int $id): int
    {
        $set = $this->db->queryF('SELECT kind FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        return (int) ($this->db->fetchAssoc($set)['kind'] ?? 0);
    }

    public function setKind(int $id, int $kind): void
    {
        $this->db->update(self::TABLE, ['kind' => ['integer', $kind]], ['id' => ['integer', $id]]);
    }

    /** @return array<int, list<string>> profile id => titles of the school forms using it */
    public function byProfile(): array
    {
        $set = $this->db->query('SELECT title, profile_id FROM ' . self::TABLE . ' WHERE profile_id > 0 ORDER BY title');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['profile_id']][] = (string) $row['title'];
        }
        return $list;
    }

    /** Creates ($id = 0) or renames a school form; returns its id. */
    public function save(int $id, string $title): int
    {
        $title = mb_substr(trim($title), 0, 255);
        if ($id > 0) {
            $this->db->update(self::TABLE, ['title' => ['text', $title]], ['id' => ['integer', $id]]);
            return $id;
        }
        $id = $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, ['id' => ['integer', $id], 'title' => ['text', $title], 'position' => ['integer', 0]]);
        return $id;
    }

    /** Deletes the school form with its stages and their field assignments. */
    public function delete(int $id, StageRepository $stages): void
    {
        foreach ([Stage::MINOR, Stage::ADULT] as $group) {
            foreach ($stages->forForm($id, $group) as $stage) {
                $stages->delete($stage->id);
            }
        }
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }
}
