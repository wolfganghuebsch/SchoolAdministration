<?php

declare(strict_types=1);

namespace SchoolAdministration\Help\Gui;

use SchoolAdministration\Config\PluginName;
use SchoolAdministration\Help\HelpBook;
use SchoolAdministration\Help\PageHelp;

/**
 * "Hilfe" and "Beispielszenarien" at the right of the title (user message
 * 2026-12-28). Both open in a new tab of the browser, so nothing typed on
 * the page is lost. The help opens at the section of this page.
 */
final class HelpButtons
{
    /**
     * @param list<string> $keys what else tells the page, after the introductions shown on it
     */
    public static function html(object $gui, string $cmd, \ilSchoolAdministrationPlugin $plugin, array $keys): string
    {
        global $DIC;
        $DIC->ui()->mainTemplate()->addCss($plugin->getDirectory() . '/templates/css/feedback.css');
        $ctrl = $DIC->ctrl();
        $place = HelpBook::load(HelpBook::HELP, $DIC->language()->getLangKey())->find([...PageHelp::keys(), ...$keys]);
        $ctrl->setParameter($gui, HelpPage::PARAM_TOPIC, $place[0] ?? null);
        // the first section stands right below the title of its topic
        $section = $place[1] ?? '';
        $help = $ctrl->getLinkTarget($gui, $cmd, $section === 's1' ? '' : $section);
        $ctrl->setParameter($gui, HelpPage::PARAM_TOPIC, null);
        $ctrl->setParameter($gui, HelpPage::PARAM_BOOK, HelpBook::SCENARIOS);
        $scenarios = $ctrl->getLinkTarget($gui, $cmd);
        $ctrl->setParameter($gui, HelpPage::PARAM_BOOK, null);
        return self::link($plugin->txt('help_button'), $help) . self::link($plugin->txt('help_scenarios'), $scenarios);
    }

    /** The buttons as one group with the name of the plugin, so nobody takes them for buttons of ILIAS. */
    public static function bar(string $buttons): string
    {
        $name = htmlspecialchars(PluginName::get(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<div class="xsa-fb-open" role="group" aria-label="' . $name . '"><span class="xsa-fb-name" aria-hidden="true">' . $name . '</span>'
            . $buttons . '</div>';
    }

    /** As the standard button of the UI framework, which cannot open a new tab. */
    private static function link(string $label, string $url): string
    {
        return '<a class="btn btn-default" target="_blank" rel="noopener" href="' . htmlspecialchars($url, ENT_QUOTES) . '">'
            . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
    }
}
