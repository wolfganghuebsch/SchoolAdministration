<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;

/**
 * Who may use the tab "Verwaltung" of a School Administration object:
 * "write" on the object AND a school management role of the administration
 * (tab Roles), or the ILIAS administrator. An additional check on top of
 * RBAC, never instead of it.
 */
final class SchoolAccess
{
    public static function mayManage(int $refId, int $userId): bool
    {
        global $DIC;
        if (!$DIC->access()->checkAccessOfUser($userId, 'write', '', $refId)) {
            return false;
        }
        $roles = (new EntityRoleRepository($DIC->database()))->getRoles(Entity::MANAGEMENT);
        $roles[] = SYSTEM_ROLE_ID;
        return $DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($userId, $roles);
    }

    /**
     * Who may use the tab "Verwaltung" (Kollegium, Rechte, Klassenlisten):
     * the school management (see mayManage), the class teachers of its
     * Kollegium and the person who created the object, with "write" (user
     * decisions 2026-12-16). Creating the object
     * gives no other rights of the management.
     */
    public static function mayAdminister(int $refId, int $userId): bool
    {
        global $DIC;
        if (self::mayManage($refId, $userId)) {
            return true;
        }
        $objId = (int) \ilObject::_lookupObjId($refId);
        // class teachers may do everything in their object (user decision 2026-12-16)
        if ($objId > 0 && Staff::isClassTeacher($objId, $userId) && $DIC->access()->checkAccessOfUser($userId, 'write', '', $refId)) {
            return true;
        }
        // an object of an ILIAS group: its administrators are the class teachers, not who made it (user decision 2026-12-26)
        if ($objId > 0 && Staff::isRestricted($objId)) {
            return false;
        }
        return $objId > 0 && $userId > 0 && (int) \ilObject::_lookupOwner($objId) === $userId
            && $DIC->access()->checkAccessOfUser($userId, 'write', '', $refId);
    }
}
