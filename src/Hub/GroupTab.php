<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\PluginName;

/**
 * The tab "Schulias" of ILIAS groups and courses (user
 * decision 2026-12-26). ILIAS lets only a user interface plugin add tabs, so the
 * small plugin SchoolAdministrationTab (companion/) asks here for the link. Teachers
 * see the tab in every group and course; with an object it opens the
 * object, without one the page to set it up.
 */
final class GroupTab
{
    public const ID = 'xsa_easyclass';

    /** The name of the plugin (Administration › General › Name). */
    public static function label(): string
    {
        return PluginName::get();
    }

    /** Link of the tab, null: the person does not see it. */
    public static function link(int $groupRefId, int $userId): ?string
    {
        global $DIC;
        if (!Placement::instance()->hasTab() || !GroupStaff::isGroup($groupRefId) || self::isOwnGroup($groupRefId)
            || !(GroupStaff::isTeacher($userId) || GroupStaff::isManagement($userId))
            || !$DIC->access()->checkAccessOfUser($userId, 'read', '', $groupRefId)) {
            return null;
        }
        $objId = (new GroupLink($DIC->database()))->objectOf($groupRefId);
        if ($objId > 0) {
            $refId = GroupLink::aliveRef($objId);
            return $DIC->access()->checkAccessOfUser($userId, 'read', '', $refId) ? (string) \ilLink::_getLink($refId, 'xsa') : null;
        }
        $DIC->ctrl()->setParameterByClass(\ilSchoolAdministrationGroupGUI::class, \ilSchoolAdministrationGroupGUI::PARAM, $groupRefId);
        $link = $DIC->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, \ilSchoolAdministrationGroupGUI::class], 'show');
        $DIC->ctrl()->setParameterByClass(\ilSchoolAdministrationGroupGUI::class, \ilSchoolAdministrationGroupGUI::PARAM, null);
        return $link;
    }

    /** The groups the plugin itself makes for a consultation day are no classes. */
    public static function isOwnGroup(int $refId): bool
    {
        global $DIC;
        $set = $DIC->database()->queryF('SELECT entry_id FROM xsa_tcd_booking WHERE grp_ref_id = %s', ['integer'], [$refId]);
        return $DIC->database()->fetchAssoc($set) !== null;
    }
}
