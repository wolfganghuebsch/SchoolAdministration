<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

/**
 * The box of an entry when something of the class is missing that is entered
 * in another tab of the object: who may do it gets the button there (with the
 * way back, see ReturnTo), everybody else reads whom to ask.
 */
final class MissingBox
{
    /** The class has no students yet. */
    public static function students(\ilSchoolAdministrationEntryGUI $gui, \ilPlugin $plugin, string $from): string
    {
        return self::box(
            $plugin,
            'stu_none',
            \ilSchoolAdministrationManageGUI::mayUse($gui->getRefId()) ? ReturnTo::link($gui, 'classes_upload', $from) : null
        );
    }

    /** @param string|null $link to "Liste einlesen", null: the person may not */
    public static function box(\ilPlugin $plugin, string $key, ?string $link): string
    {
        global $DIC;
        $ui = $DIC->ui()->factory();
        $box = $ui->messageBox()->info($plugin->txt($key) . ($link === null ? ' ' . $plugin->txt($key . '_ask') : ''));
        if ($link !== null) {
            $box = $box->withButtons([$ui->button()->standard($plugin->txt($key . '_button'), $link)]);
        }
        return $DIC->ui()->renderer()->render($box);
    }
}
