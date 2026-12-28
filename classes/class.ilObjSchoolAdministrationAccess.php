<?php

declare(strict_types=1);

class ilObjSchoolAdministrationAccess extends ilObjectPluginAccess
{
    /** Administration › General › Rollen: roles that never see an object of the plugin (user decision 2026-12-18). */
    public const BLOCKED_ROLES = 'blocked_roles';

    /** @var array<int, bool> */
    private static array $blocked = [];

    public function _checkAccess(string $cmd, string $permission, int $ref_id, int $obj_id, ?int $user_id = null): bool
    {
        global $DIC;
        $user_id = $user_id ?? $DIC->user()->getId();

        // "Rollen ohne Zugang": on top of the ILIAS rights, never instead of them
        if (self::isBlocked((int) $user_id)) {
            return false;
        }

        // an object of an ILIAS group (or once of one): only its people (user decision 2026-12-26)
        if (!self::mayEnterGroupObject($permission, $obj_id, (int) $user_id)) {
            return false;
        }

        if ($permission === 'read'
            && !self::checkOnline($obj_id)
            && !$DIC->access()->checkAccessOfUser($user_id, 'write', '', $ref_id)) {
            return false;
        }
        return true;
    }

    /**
     * The teacher role may read and write every object made from a group,
     * so here is decided who really gets in: the Kollegium (administrators
     * and teachers of the group and those added by hand), teachers who may
     * read the group, and the school management. Others, e.g. companies of a
     * consultation day, only read, as far as ILIAS lets them.
     */
    private static function mayEnterGroupObject(string $permission, int $objId, int $userId): bool
    {
        if (!\SchoolAdministration\School\Staff::isRestricted($objId)
            || \SchoolAdministration\School\Staff::isTeacher($objId, $userId)
            || \SchoolAdministration\Hub\GroupStaff::isManagement($userId)) {
            return true;
        }
        return in_array($permission, ['visible', 'read'], true) && !\SchoolAdministration\Hub\GroupStaff::isTeacher($userId);
    }

    /** The user has one of the "Rollen ohne Zugang" (never the ILIAS administrator). */
    public static function isBlocked(int $userId): bool
    {
        if (isset(self::$blocked[$userId])) {
            return self::$blocked[$userId];
        }
        global $DIC;
        $roles = (new \SchoolAdministration\Config\Settings())->getIntList(self::BLOCKED_ROLES);
        $blocked = false;
        if ($roles !== [] && $userId > 0) {
            $assigned = array_map('intval', $DIC->rbac()->review()->assignedRoles($userId));
            $blocked = !in_array(SYSTEM_ROLE_ID, $assigned, true) && array_intersect($roles, $assigned) !== [];
        }
        return self::$blocked[$userId] = $blocked;
    }

    public static function checkOnline(int $obj_id): bool
    {
        global $DIC;
        $db = $DIC->database();
        $set = $db->queryF('SELECT is_online FROM xsa_data WHERE id = %s', ['integer'], [$obj_id]);
        $row = $db->fetchAssoc($set);
        return (bool) ($row['is_online'] ?? false);
    }
}
