<?php

declare(strict_types=1);

use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\OwnAbsences;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\Modules\ClassBook\Gui\OwnBlock;

/**
 * "Meine Fehlzeiten": all days the logged-in student missed or was late,
 * opened from the block on the dashboard. Shows ONLY the own days (confirmed
 * account link) and takes no parameter, so nobody else can be asked for.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationMyAbsencesGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationMyAbsencesGUI
{
    private ilPlugin $plugin;
    private BookTexts $texts;

    public function executeCommand(): void
    {
        global $DIC;
        $this->plugin = $DIC['component.factory']->getPlugin('xsa');
        $this->texts = new BookTexts($this->plugin);
        $books = OwnAbsences::forUser($DIC->database(), (int) $DIC->user()->getId());
        $tpl = $DIC->ui()->mainTemplate();
        $tpl->loadStandardTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/class_book.css');
        $tpl->setTitle($this->plugin->txt('cb_own_title'));
        $tpl->setTitleIcon(ilUtil::getImagePath('standard/icon_cal.svg'));
        $DIC->tabs()->setBackTarget($this->plugin->txt('cb_own_back'), 'ilias.php?baseClass=ilDashboardGUI&cmd=jumpToSelectedItems');
        $render = static fn(mixed $component): string => $DIC->ui()->renderer()->render($component);
        $box = $DIC->ui()->factory()->messageBox();
        if ($books === []) {
            $tpl->setContent($render($box->info($this->plugin->txt('cb_own_gone'))));
        } else {
            $html = '<p>' . $this->e($this->plugin->txt('cb_own_info')) . '</p>';
            $open = false;
            foreach ($books as $book) {
                $counts = Statistics::count($book['marks']);
                $days = OwnAbsences::days($book['marks']);
                $open = $open || array_filter($days, static fn(array $d): bool => in_array('F', $d['states'], true)) !== [];
                $html .= (count($books) > 1 ? '<h2>' . $this->e(ilObjSchoolAdministration::lookupClassTitle($book['obj_id'])) . '</h2>' : '')
                    . '<div class="xsa-cb-summary xsa-cb-ownsum">' . OwnBlock::numbers($this->plugin, [$counts]) . '</div>'
                    . ($days === [] ? $render($box->success($this->plugin->txt('cb_own_none'))) : $this->table($days));
            }
            $due = (new ClassBookSettings())->dueDays();
            $tpl->setContent(($open && $due > 0 ? $render($box->info(sprintf($this->plugin->txt('cb_own_due'), $due))) : '') . $html);
        }
        $tpl->printToStdout();
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    /** @param array<string, array{whole: bool, missed: list<string>, late: array<string, int>, states: list<string>}> $days */
    private function table(array $days): string
    {
        $rows = '';
        foreach ($days as $day => $d) {
            $what = [];
            if ($d['missed'] !== []) {
                $what[] = $d['whole'] ? $this->plugin->txt('cb_whole_day') : sprintf($this->plugin->txt('cb_own_hours'), implode(', ', array_map(Blocks::label(...), $d['missed'])));
            }
            foreach ($d['late'] as $block => $minutes) {
                $what[] = $minutes > 0 ? sprintf($this->plugin->txt('cb_own_late_minutes'), Blocks::label((string) $block), $minutes) : sprintf($this->plugin->txt('cb_own_late_hour'), Blocks::label((string) $block));
            }
            $states = array_map(fn(string $m): string => '<span class="xsa-cb-chip" data-mark="' . $m . '">' . $this->e($this->plugin->txt($m === 'F' ? 'cb_own_mark_f' : 'cb_mark_' . strtolower($m))) . '</span>', $d['states']);
            $rows .= '<tr><td>' . $this->e(mb_substr($this->texts->dayName((string) $day), 0, 2) . ' ' . BookTexts::date((string) $day, 'd.m.y')) . '</td><td>'
                . implode('<br>', array_map($this->e(...), $what)) . '</td><td>' . implode(' ', $states) . '</td></tr>';
        }
        return '<table class="xsa-cb-table xsa-cb-owndays"><thead><tr><th>' . $this->e($this->plugin->txt('cb_col_day')) . '</th><th>' . $this->e($this->plugin->txt('cb_col_missed'))
            . '</th><th>' . $this->e($this->plugin->txt('cb_own_status')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }
}
