<?php

declare(strict_types=1);

class ilObjSchoolAdministrationAccess extends ilObjectPluginAccess
{
    public function _checkAccess(string $cmd, string $permission, int $ref_id, int $obj_id, ?int $user_id = null): bool
    {
        global $DIC;
        $user_id = $user_id ?? $DIC->user()->getId();

        if ($permission === 'read'
            && !self::checkOnline($obj_id)
            && !$DIC->access()->checkAccessOfUser($user_id, 'write', '', $ref_id)) {
            return false;
        }
        return true;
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
