<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Explanation on top of a page: at most two short sentences visible, the
 * rest in a collapsed "Learn more" (core accordion, all closed). The rest
 * comes from the language variable "<key>_more" if it exists.
 */
final class Intro
{
    public static function html(\ilPlugin $plugin, string $key): string
    {
        return self::compose($plugin, '<p>' . self::e($plugin->txt($key)) . '</p>', self::more($plugin, $key), $key);
    }

    /**
     * Any visible HTML and any hidden HTML (e.g. several paragraphs).
     * $id must be unique on the page, $label is the language key of the
     * line to open it.
     */
    public static function compose(\ilPlugin $plugin, string $visible, string $hidden, string $id, string $label = 'more_info'): string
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

    /** "<p>…</p>" of "<key>_more", or '' if there is no such language variable. */
    public static function more(\ilPlugin $plugin, string $key): string
    {
        $text = $plugin->txt($key . '_more');
        // ILIAS returns "-<module>_<key>-" for a missing variable
        return str_starts_with($text, '-') && str_ends_with($text, '_more-') ? '' : '<p>' . self::e($text) . '</p>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
