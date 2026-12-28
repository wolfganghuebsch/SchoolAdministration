<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ConfigCheck;

/**
 * "Das fehlt noch" on top of the plugin administration: what has to be done
 * once before teachers can work (user message 2026-12-28, "ich als admin habe
 * nicht mitbekommen dass ich den anlegen muss und wo überhaupt und warum").
 * Everything else that could be better is only on "Konfiguration prüfen".
 */
final class SetupBox
{
    public static function html(\ilSchoolAdministrationConfigGUI $gui, \ilPlugin $plugin): string
    {
        global $DIC;
        $findings = (new ConfigCheck($DIC->database(), $plugin))->run();
        $setup = array_values(array_filter($findings, static fn(array $f): bool => $f['setup']));
        if ($setup === []) {
            return '';
        }
        $ui = $DIC->ui();
        $box = $ui->factory()->messageBox()->failure(htmlspecialchars($plugin->txt('setup_title'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $all = $ui->factory()->link()->standard($plugin->txt('setup_all'), $DIC->ctrl()->getLinkTarget($gui, 'check_show'));
        return $ui->renderer()->render($box) . self::rows($gui, $plugin, $setup) . '<p>' . $ui->renderer()->render($all) . '</p><hr>';
    }

    /** @param list<array{level: string, text: string, tab: string, setup: bool}> $findings */
    public static function rows(object $gui, \ilPlugin $plugin, array $findings): string
    {
        global $DIC;
        $rows = '';
        foreach ($findings as $f) {
            $button = '';
            if ($f['tab'] !== '') {
                $isCommand = str_contains($f['tab'], '_');
                $button = $DIC->ui()->renderer()->render($DIC->ui()->factory()->button()->standard(
                    $plugin->txt($isCommand ? 'chk_open_' . $f['tab'] : 'chk_open'),
                    $DIC->ctrl()->getLinkTarget($gui, $isCommand ? $f['tab'] : $f['tab'] . '_show')
                ));
            }
            $rows .= '<tr><td>' . htmlspecialchars($f['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</td><td class="text-right" style="white-space:nowrap">' . $button . '</td></tr>';
        }
        return '<table class="table table-striped table-condensed"><tbody>' . $rows . '</tbody></table>';
    }
}
