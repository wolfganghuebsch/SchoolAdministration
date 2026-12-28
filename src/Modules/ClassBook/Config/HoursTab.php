<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Klassenbuch › Stunden: the hours of a day with their times, two
 * or more joined to one block (default 1./2., 3./4., 5./6., 7./8.). One row
 * per hour; a row without a tick in "gibt es" ends the day.
 */
final class HoursTab extends ConfigTab
{
    private const P_COUNT = 'cb_count';
    private const P_HOUR = 'cb_hour';

    public function getId(): string
    {
        return 'cbhours';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : $this->show();
    }

    private function show(): string
    {
        $blocks = (new ClassBookSettings())->blocks();
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $options = '';
        for ($n = 1; $n <= Blocks::MAX_HOURS; $n++) {
            $options .= '<option value="' . $n . '"' . ($n === count($blocks->hours) ? ' selected' : '') . '>' . $n . '</option>';
        }
        $rows = '';
        for ($h = 1; $h <= Blocks::MAX_HOURS; $h++) {
            $hour = $blocks->hours[$h] ?? ['start' => '', 'end' => '', 'join' => $h % 2 === 0];
            $name = self::P_HOUR . '[' . $h . ']';
            $rows .= '<tr data-cb-hour="' . $h . '"' . ($h > count($blocks->hours) ? ' hidden' : '') . '><th scope="row">' . $h . '.</th>'
                . '<td><input type="time" class="form-control" name="' . $name . '[start]" value="' . $hour['start'] . '" aria-label="' . $e($h . '. ' . $this->txt('cb_hour_start')) . '"></td>'
                . '<td><input type="time" class="form-control" name="' . $name . '[end]" value="' . $hour['end'] . '" aria-label="' . $e($h . '. ' . $this->txt('cb_hour_end')) . '"></td>'
                . '<td>' . ($h > 1 ? '<label><input type="checkbox" name="' . $name . '[join]" value="1"' . ($hour['join'] ? ' checked' : '') . '> '
                    . $e(sprintf($this->txt('cb_hour_join'), $h - 1)) . '</label>' : '') . '</td></tr>';
        }
        $labels = implode(' · ', array_map(Blocks::label(...), array_map('strval', array_keys($blocks->all()))));
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/class_book.css');
        $tpl->addJavaScript($this->plugin->getDirectory() . '/js/class_book.js');
        $html = '<form method="post" action="' . $e($this->formAction('save')) . '" class="xsa-cb-hours">'
            . '<p>' . $e(sprintf($this->txt('cb_blocks_now'), $labels)) . '</p>'
            . '<p><label for="xsa_cb_count">' . $e($this->txt('cb_hour_count')) . '</label> '
            . '<select id="xsa_cb_count" class="form-control" name="' . self::P_COUNT . '">' . $options . '</select></p>'
            . '<table><thead><tr><th>' . $e($this->txt('cb_hour')) . '</th><th>' . $e($this->txt('cb_hour_start')) . '</th><th>' . $e($this->txt('cb_hour_end'))
            . '</th><th>' . $e($this->txt('cb_hour_double')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p><button type="submit" class="btn btn-primary" name="cmd[' . $this->cmd('save') . ']">' . $e($this->lng('save')) . '</button></p></form>';
        return Intro::html($this->plugin, 'cb_cfg_hours_info')
            . $this->render($this->ui->panel()->standard($this->txt('cfg_tab_cbhours'), $this->ui->legacy($html)));
    }

    private function save(): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $count = max(1, min(Blocks::MAX_HOURS, (int) ($body[self::P_COUNT] ?? Blocks::DEFAULT_HOURS)));
        $posted = is_array($body[self::P_HOUR] ?? null) ? $body[self::P_HOUR] : [];
        $rows = [];
        for ($h = 1; $h <= $count; $h++) {
            $rows[] = $posted[$h] ?? [];
        }
        (new ClassBookSettings())->saveBlocks(Blocks::clean($rows));
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
