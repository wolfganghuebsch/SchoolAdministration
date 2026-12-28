<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback\Gui;

use SchoolAdministration\Feedback\PageContext;
use SchoolAdministration\Help\Gui\HelpButtons;
use SchoolAdministration\School\Gui\EventsTab;
use SchoolAdministration\School\Staff;

/**
 * "Idee oder Problem?" (user decision 2026-12-26): one button on every page
 * of an object, at the right of the title (header action of the core
 * template, like the portfolio), beside "Hilfe" and "Beispielszenarien"
 * (user message 2026-12-28). Only for teachers and the school management;
 * companies, students and parents never see them.
 */
final class FeedbackButton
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
     * @param string $area   name of the module or page, '' if the active tab says it
     * @param string $module id of the module opened, for the help
     */
    public function show(string $area = '', string $module = ''): void
    {
        global $DIC;
        if (!self::mayUse($this->gui->getModuleRefId(), $this->gui->getModuleObjId(), (int) $DIC->user()->getId())) {
            return;
        }
        $tabs = $DIC->tabs();
        $request = $DIC->http()->request();
        $ctrl = $DIC->ctrl();
        // ilCtrl does not encode the values
        $ctrl->setParameter($this->gui, PageContext::PARAM_PAGE, rawurlencode(PageContext::label([$area, self::active($tabs->target), self::active($tabs->sub_target)])));
        $ctrl->setParameter($this->gui, PageContext::PARAM_BACK, rawurlencode(PageContext::backOf($request->getMethod(), $request->getUri()->getPath(), $request->getUri()->getQuery())));
        $link = $ctrl->getLinkTarget($this->gui, FeedbackPage::CMD_SHOW);
        $ctrl->setParameter($this->gui, PageContext::PARAM_PAGE, null);
        $ctrl->setParameter($this->gui, PageContext::PARAM_BACK, null);

        $tpl = $DIC->ui()->mainTemplate();
        self::addCss($this->plugin);
        $help = array_filter([
            'cmd:' . $ctrl->getCmd(),
            self::activeId($tabs->sub_target),
            // an entry has tabs of its own with names other pages use too
            $module !== '' ? '' : self::activeId($tabs->target),
            $module !== '' ? 'module:' . $module : '',
        ]);
        $tpl->setHeaderActionMenu(HelpButtons::bar(HelpButtons::html($this->gui, self::CMD_HELP, $this->plugin, array_values($help)) . $DIC->ui()->renderer()->render(
            $DIC->ui()->factory()->button()->standard($this->plugin->txt('fb_button'), $link)
        )));
    }

    public static function addCss(\ilSchoolAdministrationPlugin $plugin): void
    {
        global $DIC;
        $DIC->ui()->mainTemplate()->addCss($plugin->getDirectory() . '/templates/css/feedback.css');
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
