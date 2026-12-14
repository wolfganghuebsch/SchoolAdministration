<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Which booking object stands for which team and time (xsa_tcd_slot).
 * ILIAS itself only knows the object; this link is the plugin's part.
 */
final class SlotObjectRepository
{
    private const TABLE = 'xsa_tcd_slot';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<SlotObject> sorted by team order is up to the caller; here by time */
    public function byEntry(int $entryId): array
    {
        $result = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY team_id, slot_from',
            ['integer'],
            [$entryId]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $list[] = new SlotObject(
                (int) $row['book_obj_id'],
                (int) $row['entry_id'],
                (int) $row['team_id'],
                (string) $row['slot_from'],
                (string) $row['slot_to']
            );
        }
        return $list;
    }

    /** @return array<int, SlotObject> object id => slot */
    public function byObject(int $entryId): array
    {
        $map = [];
        foreach ($this->byEntry($entryId) as $slot) {
            $map[$slot->objectId] = $slot;
        }
        return $map;
    }

    /** @return list<SlotObject> */
    public function byTeam(int $entryId, int $teamId): array
    {
        return array_values(array_filter($this->byEntry($entryId), static fn(SlotObject $s) => $s->teamId === $teamId));
    }

    public function add(SlotObject $slot): void
    {
        $this->db->replace(self::TABLE, ['book_obj_id' => ['integer', $slot->objectId]], [
            'entry_id' => ['integer', $slot->entryId],
            'team_id' => ['integer', $slot->teamId],
            'slot_from' => ['text', $slot->from],
            'slot_to' => ['text', $slot->to],
        ]);
    }

    /** @param list<int> $objectIds */
    public function delete(array $objectIds): void
    {
        if ($objectIds !== []) {
            $this->db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE ' . $this->db->in('book_obj_id', $objectIds, false, 'integer'));
        }
    }

    public function deleteEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
