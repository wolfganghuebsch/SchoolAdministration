<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * Teams of a consultation day entry (xsa_tcd_team) and their teachers
 * as ILIAS user ids (xsa_tcd_team_member).
 */
final class TeamRepository
{
    private const TABLE = 'xsa_tcd_team';
    private const MEMBERS = 'xsa_tcd_team_member';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<Team> sorted by name (natural order, Team::sortByName()) */
    public function getByEntry(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY sorting, id',
            ['integer'],
            [$entryId]
        );
        $teams = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $teams[] = $this->toTeam($row);
        }
        return Team::sortByName($teams);
    }

    public function get(int $id, int $entryId): ?Team
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE id = %s AND entry_id = %s',
            ['integer', 'integer'],
            [$id, $entryId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toTeam($row) : null;
    }

    /** Saves the team with its teachers; new teams are added at the end. */
    public function save(Team $team): int
    {
        $values = [
            'entry_id' => ['integer', $team->entryId],
            'name' => ['text', $team->name],
            'teachers' => ['text', $team->legacyTeachers],
            'room' => ['text', $team->room],
            'pool_ref_id' => ['integer', $team->poolRefId],
            'book_obj_id' => ['integer', $team->bookObjId],
            'classes' => ['text', json_encode(array_values(array_unique(array_filter(array_map('trim', $team->classes), 'strlen'))), JSON_UNESCAPED_UNICODE)],
        ];
        $id = $team->id;
        if ($id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $id]]);
        } else {
            $id = $this->db->nextId(self::TABLE);
            $set = $this->db->queryF('SELECT MAX(sorting) s FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$team->entryId]);
            $row = $this->db->fetchAssoc($set);
            $this->db->insert(self::TABLE, $values + [
                'id' => ['integer', $id],
                'sorting' => ['integer', (int) ($row['s'] ?? 0) + 10],
            ]);
        }
        $this->db->manipulateF('DELETE FROM ' . self::MEMBERS . ' WHERE team_id = %s', ['integer'], [$id]);
        foreach (array_unique($team->userIds) as $userId) {
            $this->db->insert(self::MEMBERS, [
                'team_id' => ['integer', $id],
                'usr_id' => ['integer', $userId],
            ]);
        }
        return $id;
    }

    /** Moves a team one place up (-1) or down (+1). */
    public function move(int $id, int $entryId, int $direction): void
    {
        $ids = array_map(static fn(Team $t) => $t->id, $this->getByEntry($entryId));
        foreach (Team::move($ids, $id, $direction) as $index => $teamId) {
            $this->db->update(
                self::TABLE,
                ['sorting' => ['integer', ($index + 1) * 10]],
                ['id' => ['integer', $teamId]]
            );
        }
    }

    public function delete(int $id, int $entryId): void
    {
        if ($this->get($id, $entryId) === null) {
            return;
        }
        $this->db->manipulateF('DELETE FROM ' . self::MEMBERS . ' WHERE team_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }

    public function deleteByEntry(int $entryId): void
    {
        foreach ($this->getByEntry($entryId) as $team) {
            $this->delete($team->id, $entryId);
        }
    }

    public function copy(int $fromEntryId, int $toEntryId): void
    {
        foreach ($this->getByEntry($fromEntryId) as $team) {
            $this->save(new Team(0, $toEntryId, $team->name, $team->legacyTeachers, $team->room, $team->userIds, 0, $team->poolRefId, 0, $team->classes));
        }
    }

    /** @return list<int> */
    private function getUserIds(int $teamId): array
    {
        $set = $this->db->queryF(
            'SELECT usr_id FROM ' . self::MEMBERS . ' WHERE team_id = %s ORDER BY usr_id',
            ['integer'],
            [$teamId]
        );
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['usr_id'];
        }
        return $ids;
    }

    /** @param array<string, mixed> $row */
    private function toTeam(array $row): Team
    {
        return new Team(
            (int) $row['id'],
            (int) $row['entry_id'],
            (string) ($row['name'] ?? ''),
            (string) ($row['teachers'] ?? ''),
            (string) ($row['room'] ?? ''),
            $this->getUserIds((int) $row['id']),
            (int) $row['sorting'],
            (int) ($row['pool_ref_id'] ?? 0),
            (int) ($row['book_obj_id'] ?? 0),
            self::classes((string) ($row['classes'] ?? ''))
        );
    }

    /** @return list<string> */
    private static function classes(string $json): array
    {
        $list = json_decode($json !== '' ? $json : '[]', true);
        return is_array($list) ? array_values(array_filter(array_map('strval', $list), 'strlen')) : [];
    }
}
