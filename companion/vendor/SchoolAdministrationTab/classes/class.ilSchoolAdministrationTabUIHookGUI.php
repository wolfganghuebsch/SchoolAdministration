<?php

declare(strict_types=1);

use SchoolAdministration\Hub\GroupTab;
use SchoolAdministration\Modules\ClassBook\Gui\OwnBlock;
use SchoolAdministration\Modules\ClassBook\Gui\ToBookButton;
use SchoolAdministration\Modules\ClassBook\Share\TaskButton;

/**
 * Called by ilTabsGUI before the tabs of a page are drawn. The tab is only
 * added beside the usual tabs of a group or course ("view_content" or
 * "info_short" is there), after "Content". On the page of a task from the class
 * book it also asks for the button "Erledigt", on files, learning modules and
 * exercises for "Ins Klassenbuch", and on the dashboard for the block "Meine
 * Fehlzeiten". An error here never breaks the page.
 */
class ilSchoolAdministrationTabUIHookGUI extends ilUIHookPluginGUI
{
    private const MAIN_PLUGIN = 'xsa';

    public function modifyGUI(string $a_comp, string $a_part, array $a_par = []): void
    {
        $tabs = $a_par['tabs'] ?? null;
        if ($a_part !== 'tabs' || !$tabs instanceof ilTabsGUI) {
            return;
        }
        global $DIC;
        try {
            if (!isset($DIC['component.repository']) || !$DIC['component.repository']->hasActivatedPlugin(self::MAIN_PLUGIN)) {
                return;
            }
            // "Erledigt" on a task from the class book
            if (class_exists(TaskButton::class)) {
                TaskButton::add();
            }
            // "Ins Klassenbuch" on files, learning modules, exercises
            if (class_exists(ToBookButton::class)) {
                ToBookButton::add($tabs);
            }
            $position = $this->position($tabs);
            if ($position === null || !class_exists(GroupTab::class)) {
                return;
            }
            $refId = $this->groupRefId();
            if ($refId === 0 || ilMemberViewSettings::getInstance()->isActive()) {
                return;
            }
            $link = GroupTab::link($refId, (int) $DIC->user()->getId());
            if ($link === null) {
                return;
            }
            $tabs->addTab(GroupTab::ID, GroupTab::label(), $link);
            $own = array_pop($tabs->target);
            array_splice($tabs->target, $position, 0, [$own]);
        } catch (Throwable $e) {
            $DIC->logger()->root()->error('xsatab: ' . $e->getMessage());
        }
    }

    /** The dashboard of a student gets the block "Meine Fehlzeiten" on top of the right column. */
    public function getHTML(string $a_comp, string $a_part, array $a_par = []): array
    {
        $keep = ['mode' => self::KEEP, 'html' => ''];
        if ($a_part !== 'right_column' || !str_ends_with($a_comp, 'Dashboard')) {
            return $keep;
        }
        global $DIC;
        try {
            if (!isset($DIC['component.repository']) || !$DIC['component.repository']->hasActivatedPlugin(self::MAIN_PLUGIN) || !class_exists(OwnBlock::class)) {
                return $keep;
            }
            $html = OwnBlock::html();
            return $html === '' ? $keep : ['mode' => self::PREPEND, 'html' => $html];
        } catch (Throwable $e) {
            $DIC->logger()->root()->error('xsatab: ' . $e->getMessage());
            return $keep;
        }
    }

    /** Where the tab goes (after "Content"), null: no page with the usual tabs, or the tab is there already. */
    private function position(ilTabsGUI $tabs): ?int
    {
        $position = null;
        foreach (array_values($tabs->target) as $index => $target) {
            $id = (string) ($target['id'] ?? '');
            if ($id === GroupTab::ID) {
                return null;
            }
            if ($id === 'view_content') {
                $position = $index + 1;
            } elseif ($id === 'info_short' && $position === null) {
                $position = $index;
            }
        }
        return $position;
    }

    /** The group or course whose page is open, 0: another page. */
    private function groupRefId(): int
    {
        global $DIC;
        $path = array_map('strtolower', array_map('strval', $DIC->ctrl()->getCurrentClassPath()));
        if (array_intersect(['ilobjgroupgui', 'ilobjcoursegui'], $path) === []) {
            return 0;
        }
        $query = $DIC->http()->wrapper()->query();
        $refId = $query->has('ref_id') ? $query->retrieve('ref_id', $DIC->refinery()->kindlyTo()->int()) : 0;
        return in_array(ilObject::_lookupType($refId, true), ['grp', 'crs'], true) ? $refId : 0;
    }
}
