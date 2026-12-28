<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use SchoolAdministration\Modules\ClassBook\Data\OwnAbsences;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;

/**
 * The block "Meine Fehlzeiten" on the dashboard of a student: three numbers
 * and the link to all days. Called by the plugin SchoolAdministrationTab.
 */
final class OwnBlock
{
    /** Empty for everybody who is not a student with a class book. */
    public static function html(): string
    {
        global $DIC;
        $books = OwnAbsences::forUser($DIC->database(), (int) $DIC->user()->getId());
        if ($books === []) {
            return '';
        }
        /** @var \ilPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $DIC->ui()->mainTemplate()->addCss($plugin->getDirectory() . '/templates/css/class_book.css');
        $ui = $DIC->ui()->factory();
        $counts = array_map(static fn(array $book): array => Statistics::count($book['marks']), $books);
        $link = $DIC->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, \ilSchoolAdministrationMyAbsencesGUI::class], 'show');
        return $DIC->ui()->renderer()->render($ui->panel()->secondary()->legacy($plugin->txt('cb_own_title'), $ui->legacy(
            self::numbers($plugin, $counts) . '<p class="xsa-cb-ownlink"><a href="' . htmlspecialchars($link, ENT_QUOTES) . '">' . htmlspecialchars($plugin->txt('cb_own_all')) . '</a></p>'
        )));
    }

    /** @param list<array<string, int>> $counts from Statistics::count(), one per class book */
    public static function numbers(\ilPlugin $plugin, array $counts): string
    {
        $sum = static fn(string ...$keys): int => array_sum(array_map(static fn(array $c): int => array_sum(array_intersect_key($c, array_flip($keys))), $counts));
        $html = '';
        foreach ([['E', $sum('E', 'A'), 'cb_own_excused'], ['F', $sum('F'), 'cb_own_open'], ['U', $sum('U'), 'cb_own_unexcused']] as [$mark, $n, $key]) {
            $html .= '<li' . ($n > 0 ? ' data-mark="' . $mark . '"' : '') . '><strong>' . $n . '</strong> ' . htmlspecialchars($plugin->txt($key)) . '</li>';
        }
        $more = [];
        if (($partly = $sum('partly')) > 0) {
            $more[] = $partly === 1 ? $plugin->txt('cb_own_partly_1') : sprintf($plugin->txt('cb_own_partly'), $partly);
        }
        if (($late = $sum('V')) > 0) {
            $more[] = sprintf($plugin->txt('cb_own_late'), $late, $sum('minutes'));
        }
        return '<ul class="xsa-cb-numbers xsa-cb-own">' . $html . '</ul>'
            . ($more !== [] ? '<p class="xsa-cb-ownmore">' . implode('<br>', array_map(htmlspecialchars(...), $more)) . '</p>' : '');
    }
}
