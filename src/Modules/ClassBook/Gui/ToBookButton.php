<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;

/**
 * "Ins Klassenbuch" on the pages of files, learning modules, exercises …
 * (user message 2026-12-27, "material hinzufügen muss auch aus ilias heraus
 * gehen"). Only for teachers with a class book that is still running: that
 * of the group the object lies in and those of their own classes.
 */
final class ToBookButton
{
    /** Called by the plugin SchoolAdministrationTab before the tabs of a page are drawn. */
    public static function add(\ilTabsGUI $tabs): void
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $refId = $query->has('ref_id') ? $query->retrieve('ref_id', $DIC->refinery()->byTrying([$DIC->refinery()->kindlyTo()->int(), $DIC->refinery()->always(0)])) : 0;
        if (!self::isStartPage($tabs) || !MaterialGui::mayAdd($refId)) {
            return;
        }
        $books = self::books($refId, (int) $DIC->user()->getId());
        if ($books === []) {
            return;
        }
        if (count($books) === 1) {
            $link = self::link($books[0], $refId);
        } else {
            $gui = \ilSchoolAdministrationToBookGUI::class;
            $DIC->ctrl()->setParameterByClass($gui, 'ref_id', $refId);
            $link = $DIC->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, $gui], 'show');
            $DIC->ctrl()->clearParametersByClass($gui);
        }
        $DIC->toolbar()->addComponent($DIC->ui()->factory()->button()->standard($DIC['component.factory']->getPlugin('xsa')->txt('cb_to_book'), $link));
    }

    /** "Content" or "Info" of the object, not its settings or an editor. */
    private static function isStartPage(\ilTabsGUI $tabs): bool
    {
        global $DIC;
        if ($DIC->http()->request()->getMethod() !== 'GET') {
            return false;
        }
        $active = $tabs->getActiveTab();
        $ids = array_map(static fn(array $t): string => (string) ($t['id'] ?? ''), array_values($tabs->target));
        return $active !== '' && in_array($active, array_filter([$ids[0] ?? '', 'content', 'view_content', 'info', 'info_short', 'id_info']), true);
    }

    /**
     * The class books a teacher can add something to now, that of the group of the object first.
     *
     * @return list<array{entry: int, obj: int, ref: int, title: string}>
     */
    public static function books(int $refId, int $userId): array
    {
        global $DIC;
        if (!ModuleRegistry::isEnabled(ClassBookModule::ID) || !(GroupStaff::isTeacher($userId) || GroupStaff::isManagement($userId))) {
            return [];
        }
        $db = $DIC->database();
        $path = array_map('intval', $DIC->repositoryTree()->getPathId($refId));
        $own = array_map('intval', \ilParticipants::_getMembershipByType($userId, ['grp', 'crs']));
        $set = $db->query('SELECT e.id, e.obj_id, l.grp_ref_id FROM xsa_entry e'
            . ' LEFT JOIN ' . GroupLink::TABLE . ' l ON l.obj_id = e.obj_id LEFT JOIN object_reference r ON r.ref_id = l.grp_ref_id'
            . ' WHERE e.module = ' . $db->quote(ClassBookModule::ID, 'text')
            . ' AND (' . $db->in('l.grp_ref_id', $path, false, 'integer') . ' OR ' . $db->in('r.obj_id', $own, false, 'integer')
            . ' OR EXISTS (SELECT 1 FROM xsa_teacher t WHERE t.obj_id = e.obj_id AND t.usr_id = ' . $db->quote($userId, 'integer') . '))');
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $module = ModuleRegistry::get(ClassBookModule::ID, $plugin);
        $entries = new EntryRepository($db);
        $repo = new BookRepository($db);
        $list = [];
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            $entry = $entries->get((int) $row['id'], $objId);
            $ref = GroupLink::aliveRef($objId);
            $last = $repo->plan((int) $row['id'])->last();
            if ($entry === null || $ref === 0 || $last === null || $last < date('Y-m-d')
                || !$DIC->access()->checkAccessOfUser($userId, 'write', '', $ref) || !$module->mayAccess($entry, $userId)) {
                continue;
            }
            $here = in_array((int) $row['grp_ref_id'], $path, true);
            $list[] = [$here ? 0 : 1, \ilObject::_lookupTitle($objId) . ' – ' . $entry->title, ['entry' => $entry->id, 'obj' => $objId, 'ref' => $ref]];
        }
        sort($list);
        return array_map(static fn(array $b): array => $b[2] + ['title' => $b[1]], $list);
    }

    /** To the choice of day and hour in this class book. @param array{entry: int, ref: int} $book */
    public static function link(array $book, int $refId): string
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $hub = \ilObjSchoolAdministrationGUI::class;
        $gui = \ilSchoolAdministrationEntryGUI::class;
        $ctrl->setParameterByClass($hub, 'ref_id', $book['ref']);
        $ctrl->setParameterByClass($gui, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $book['entry']);
        $ctrl->setParameterByClass($gui, MaterialGui::P_REF, $refId);
        $link = $ctrl->getLinkTargetByClass([\ilObjPluginDispatchGUI::class, $hub, $gui], MaterialGui::FROM);
        $ctrl->clearParametersByClass($gui);
        $ctrl->clearParametersByClass($hub);
        return $link;
    }
}
