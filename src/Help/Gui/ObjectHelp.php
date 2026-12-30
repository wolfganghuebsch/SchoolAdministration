<?php

declare(strict_types=1);

namespace SchoolAdministration\Help\Gui;

use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\PageContext;
use SchoolAdministration\Feedback\PageSource;
use SchoolAdministration\School\Gui\EventsTab;
use SchoolAdministration\School\Staff;

/**
 * "Hilfe" and "Beispielszenarien" on every page of an object, at the right
 * of the title (header action of the core template, like the portfolio;
 * user message 2026-12-28). Only for teachers and the school management;
 * companies, students and parents never see them. Also names the page for
 * the button "Feedback" of the bar on top.
 */
final class ObjectHelp
{
    public const CMD_HELP = 'showHelp';

    public function __construct(private readonly \ilObjSchoolAdministrationGUI $gui, private readonly \ilSchoolAdministrationPlugin $plugin)
    {
    }

    public static function mayUse(int $refId, int $objId, int $userId): bool
    {
        global $DIC;
        return EventsTab::mayEnter($refId, $objId, $userId)
            // while the Kollegium is empty "write" is enough, as in the modules
            || (!Staff::isSetUp($objId) && $DIC->access()->checkAccessOfUser($userId, 'write', '', $refId));
    }

    /**
     * @param string $area    name of the module or page, '' if the active tab says it
     * @param string $module  id of the module opened, for the help
     * @param bool   $preview the trainer preview shows exactly what trainers see
     */
    public function show(string $area = '', string $module = '', bool $preview = false): void
    {
        global $DIC;
        $tabs = $DIC->tabs();
        PageSource::set(Feedback::PLUGIN, PageContext::label([$area, self::active($tabs->target), self::active($tabs->sub_target)]));
        if ($preview || !self::mayUse($this->gui->getModuleRefId(), $this->gui->getModuleObjId(), (int) $DIC->user()->getId())) {
            return;
        }
        $help = array_filter([
            'cmd:' . $DIC->ctrl()->getCmd(),
            self::activeId($tabs->sub_target),
            // an entry has tabs of its own with names other pages use too
            $module !== '' ? '' : self::activeId($tabs->target),
            $module !== '' ? 'module:' . $module : '',
        ]);
        $DIC->ui()->mainTemplate()->setHeaderActionMenu(HelpButtons::bar(HelpButtons::html($this->gui, self::CMD_HELP, $this->plugin, array_values($help))));
    }

    /** @param array<int, array<string, mixed>> $targets of ilTabsGUI */
    private static function activeId(array $targets): string
    {
        foreach ($targets as $target) {
            if ($target['activate'] ?? false) {
                return 'tab:' . ($target['id'] ?? '');
            }
        }
        return '';
    }

    /** @param array<int, array<string, mixed>> $targets of ilTabsGUI */
    private static function active(array $targets): string
    {
        global $DIC;
        foreach ($targets as $target) {
            if ($target['activate'] ?? false) {
                return ($target['dir_text'] ?? false) ? (string) $target['text'] : $DIC->language()->txt((string) $target['text']);
            }
        }
        return '';
    }
}
