<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

use SchoolAdministration\Help\PageHelp;

/**
 * Explanation on top of a page: at most two short sentences. Everything else
 * is in the help (resources/help, user decision 2026-12-28, replaces the
 * collapsed "Mehr erfahren"); the key of the text tells the button "Hilfe"
 * which section belongs to this page.
 */
final class Intro
{
    public static function html(\ilPlugin $plugin, string $key): string
    {
        PageHelp::shows($key);
        return '<p>' . self::e($plugin->txt($key)) . '</p>';
    }

    /**
     * Any visible HTML and any hidden HTML that is no explanation but a part
     * of the page (e.g. technical details). $id must be unique on the page,
     * $label is the language key of the line to open it.
     */
    public static function compose(\ilPlugin $plugin, string $visible, string $hidden, string $id, string $label): string
    {
        if ($hidden === '') {
            return $visible;
        }
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_more_' . $id);
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem(self::e($plugin->txt($label)), $hidden);
        return $visible . $accordion->getHTML();
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
