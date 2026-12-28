<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

/**
 * Which ILIAS group or course an object belongs to (tab "Schulias" of the
 * group, user decision 2026-12-26). One object per group, one group per
 * object. An object never leaves its group; only the administration corrects
 * the assignment. Only the link is stored; the people are always read live from
 * the group (GroupStaff). The row stays while the group is in the trash or
 * gone: the object then never falls back to "everybody with write". When
 * the administration gives the group to another object, the row stays too, with the negative object id instead of a
 * group: the teacher roles still have "write" on the object, so only its
 * own list of teachers and the school management may get in.
 */
final class GroupLink
{
    public const TABLE = 'xsa_group_link';

    /** @var array<int, int> obj id => ref id of the group, negative: disconnected */
    private static array $byObject = [];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** Ref id of the group or course, 0: the object belongs to none. */
    public function groupOf(int $objId): int
    {
        return max(0, $this->row($objId));
    }

    /** The object belongs to a group or did: "write" in ILIAS alone never lets anybody in. */
    public function isRestricted(int $objId): bool
    {
        return $this->row($objId) !== 0;
    }

    private function row(int $objId): int
    {
        if (!isset(self::$byObject[$objId])) {
            $set = $this->db->queryF('SELECT grp_ref_id FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$objId]);
            $row = $this->db->fetchAssoc($set);
            self::$byObject[$objId] = $row ? (int) $row['grp_ref_id'] : 0;
        }
        return self::$byObject[$objId];
    }

    /** Id of the object of a group, 0: none (an object in the trash does not count). */
    public function objectOf(int $groupRefId): int
    {
        $set = $this->db->queryF('SELECT obj_id FROM ' . self::TABLE . ' WHERE grp_ref_id = %s', ['integer'], [$groupRefId]);
        $row = $this->db->fetchAssoc($set);
        $objId = $row ? (int) $row['obj_id'] : 0;
        return $objId > 0 && TrashPurge::isAlive($objId) ? $objId : 0;
    }

    public function link(int $objId, int $groupRefId): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s OR grp_ref_id = %s',
            ['integer', 'integer'],
            [$objId, $groupRefId]
        );
        $this->db->insert(self::TABLE, [
            'grp_ref_id' => ['integer', $groupRefId],
            'obj_id' => ['integer', $objId],
        ]);
        self::$byObject = [];
    }

    /** Another object gets the group; this one stays restricted to its own teachers. */
    public function disconnect(int $objId): void
    {
        $this->link($objId, -$objId);
    }

    /** The object is deleted. */
    public function delete(int $objId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$objId]);
        self::$byObject = [];
    }

    /** Ref id of an object outside the trash, 0: none. */
    public static function aliveRef(int $objId): int
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return (int) $refId;
            }
        }
        return 0;
    }
}
