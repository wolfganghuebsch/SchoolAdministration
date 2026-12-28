<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;

/**
 * The teachers of an object that belongs to an ILIAS group or course, read
 * live from there (user decision 2026-12-26): the administrators are class
 * teachers, the other people of the group are teachers without the slider,
 * both ONLY with a teacher role of the administration (General › Roles).
 * Somebody without that role, e.g. a student who administrates the group,
 * is never one of them. Whoever has the teacher role and may read the group
 * sees the object like a teacher, without being listed or getting mails.
 */
final class GroupStaff
{
    /** @var list<int>|null */
    private static ?array $teachers = null;

    /**
     * @param list<int> $admins
     * @param list<int> $participants everybody in the group
     * @param list<int> $teachers     everybody with a teacher role
     * @return array<int, bool> user id => class teacher
     */
    public static function derive(array $admins, array $participants, array $teachers): array
    {
        $staff = [];
        foreach (array_unique([...$admins, ...$participants]) as $usrId) {
            if (in_array($usrId, $teachers, true)) {
                $staff[$usrId] = in_array($usrId, $admins, true);
            }
        }
        return $staff;
    }

    /** @return array<int, bool> user id => class teacher; empty if the group is gone */
    public static function of(int $groupRefId): array
    {
        if (!self::isGroup($groupRefId)) {
            return [];
        }
        $participants = \ilParticipants::getInstance($groupRefId);
        return self::derive(
            array_values(array_map('intval', $participants->getAdmins())),
            array_values(array_map('intval', $participants->getParticipants())),
            self::teachers()
        );
    }

    /** An existing group or course outside the trash. */
    public static function isGroup(int $refId): bool
    {
        return $refId > 0 && \ilObject::_exists($refId, true)
            && in_array(\ilObject::_lookupType($refId, true), ['grp', 'crs'], true)
            && !\ilObject::_isInTrash($refId);
    }

    /** The person has a teacher role and none of the "Rollen ohne Zugang". */
    public static function isTeacher(int $userId): bool
    {
        return in_array($userId, self::teachers(), true) && !\ilObjSchoolAdministrationAccess::isBlocked($userId);
    }

    /** A teacher who may read the group in ILIAS. */
    public static function mayVisit(int $groupRefId, int $userId): bool
    {
        global $DIC;
        return self::isGroup($groupRefId) && self::isTeacher($userId)
            && $DIC->access()->checkAccessOfUser($userId, 'read', '', $groupRefId);
    }

    /** School management role or ILIAS administrator (without looking at the object). */
    public static function isManagement(int $userId): bool
    {
        global $DIC;
        $roles = (new EntityRoleRepository($DIC->database()))->getRoles(Entity::MANAGEMENT);
        $roles[] = SYSTEM_ROLE_ID;
        return $DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($userId, $roles);
    }

    /** Who sets Class up in a group: its administrators with a teacher role, and the school management with "write" there. */
    public static function maySetUp(int $groupRefId, int $userId): bool
    {
        global $DIC;
        if (!self::isGroup($groupRefId) || \ilObjSchoolAdministrationAccess::isBlocked($userId)) {
            return false;
        }
        return (self::of($groupRefId)[$userId] ?? false)
            || (self::isManagement($userId) && $DIC->access()->checkAccessOfUser($userId, 'write', '', $groupRefId));
    }

    /** @return list<int> everybody with a teacher role */
    private static function teachers(): array
    {
        if (self::$teachers === null) {
            global $DIC;
            $ids = [];
            foreach ((new EntityRoleRepository($DIC->database()))->getRoles(Entity::TEACHERS) as $roleId) {
                $ids = [...$ids, ...array_map('intval', $DIC->rbac()->review()->assignedUsers($roleId))];
            }
            self::$teachers = array_values(array_unique($ids));
        }
        return self::$teachers;
    }
}
