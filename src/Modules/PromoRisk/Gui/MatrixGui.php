<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Gui;

use SchoolAdministration\Modules\PromoRisk\Data\PrEntry;
use SchoolAdministration\Modules\PromoRisk\Data\RiskCalc;
use SchoolAdministration\Modules\PromoRisk\Data\RiskLevel;
use SchoolAdministration\School\Gui\MissingBox;

/**
 * Tab "Gefährdungen": the matrix students × subjects like the grid of the
 * Notenabfrage (arrow keys, paste from Excel). A cell takes the code of a
 * risk level of the class's education programme (case does not matter) or
 * stays empty; the last column shows the highest level of the student.
 */
final class MatrixGui extends PrPage
{
    public const COMMANDS = ['prShow', 'prSave', 'prTrackSave'];
    private const POSTVAR = 'pr';

    public function execute(string $command): string
    {
        return match ($command) {
            'prSave' => $this->save(),
            'prTrackSave' => $this->saveTrack('prShow'),
            default => $this->matrix(),
        };
    }

    /** Title, class, conference and letter date above the matrix. */
    private function facts(PrEntry $entry): string
    {
        $parts = array_filter([
            $this->classTitle() !== '' ? sprintf($this->txt('pr_fact_class'), $this->classTitle()) : '',
            sprintf($this->txt('pr_fact_conference'), self::date($entry->conferenceDate)),
            sprintf($this->txt('pr_fact_letter'), self::date($entry->letterDate)),
        ]);
        return '<h3>' . $this->e($this->gui->getEntry()->title) . '</h3><p>' . $this->e(implode(' · ', $parts)) . '</p>';
    }

    /** What must be there before the matrix: education programme with levels, students. Empty if nothing is missing. */
    private function missing(array $students): string
    {
        $track = $this->trackMissing('prTrackSave');
        if ($track !== '') {
            return $track;
        }
        return $students === [] ? MissingBox::students($this->gui, $this->plugin, 'prShow') : '';
    }

    private function matrix(): string
    {
        $entry = $this->entry();
        if (!$entry->isSetUp()) {
            return $this->notReady($entry);
        }
        $levels = $this->levels();
        $students = $this->repo->students($this->entryId);
        $missing = $this->missing($students);
        if ($missing !== '') {
            return $this->facts($entry) . $missing;
        }
        $values = $this->repo->values($this->entryId);

        // name | Stufe | one cross column per subject (user decision 2026-12-16)
        $head = '<th scope="col" class="xsa-name xsa-corner">' . $this->e($this->txt('pr_student')) . '</th>'
            . '<th scope="col" class="xsa-vert"><span>' . $this->e($this->txt('pr_level')) . '</span></th>';
        foreach ($entry->subjects as $subject) {
            $head .= '<th scope="col" class="xsa-vert" title="' . $this->e($subject) . '"><span>' . $this->e($subject) . '</span></th>';
        }
        $codes = array_map(static fn(RiskLevel $l): string => $l->code, $levels);
        $levelScale = $this->e((string) json_encode($codes, JSON_UNESCAPED_UNICODE));
        $crossScale = $this->e((string) json_encode([RiskCalc::CROSS]));

        $body = '';
        $atRisk = 0;
        foreach ($students as $s) {
            $name = $this->studentName($s);
            $mine = $values[$s['id']] ?? [];
            $level = RiskCalc::studentLevel($mine, $entry->subjects, $levels);
            $crossed = RiskCalc::crossed($mine, $entry->subjects, $levels);
            $atRisk += $level !== null ? 1 : 0;
            $row = '<th scope="row" class="xsa-name">' . $this->e($name) . '</th>'
                . '<td class="xsa-cell"><input type="text" class="xsa-grade" size="2" maxlength="5" autocomplete="off" spellcheck="false"'
                . ' data-scale="' . $levelScale . '" name="' . self::POSTVAR . '[' . $s['id'] . '][level]"'
                . ' value="' . $this->e($level?->code ?? '') . '"'
                . ' title="' . $this->e($level?->name ?? '') . '"'
                . ' aria-label="' . $this->e($name . ', ' . $this->txt('pr_level')) . '"></td>';
            foreach ($entry->subjects as $i => $subject) {
                $row .= '<td class="xsa-cell"><input type="text" class="xsa-grade" size="2" maxlength="1" autocomplete="off" spellcheck="false"'
                    . ' data-scale="' . $crossScale . '" name="' . self::POSTVAR . '[' . $s['id'] . '][' . $i . ']"'
                    . ' value="' . (in_array($subject, $crossed, true) ? RiskCalc::CROSS : '') . '"'
                    . ' aria-label="' . $this->e($name . ', ' . $subject) . '"></td>';
            }
            $body .= '<tr>' . $row . '</tr>';
        }

        // only codes of the levels and "x" can be typed (checked in the browser, again on the server)
        $legend = implode(' · ', array_map(static fn(RiskLevel $l): string => $l->code . ' = ' . $l->name, $levels))
            . ' · ' . sprintf($this->txt('pr_legend_cross'), RiskCalc::CROSS);
        $this->dic->ui()->mainTemplate()->addJavaScript($this->plugin->getDirectory() . '/js/grade_grid.js');
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/css/grade_grid.css');
        return $this->intro('pr_matrix_info') . $this->facts($entry)
            . '<p>' . $this->e(sprintf($this->txt('pr_legend'), $legend)) . '</p>'
            . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'prSave')) . '">'
            . '<div class="alert alert-danger xsa-grade-error" role="alert" hidden>' . $this->e($this->txt('pr_matrix_invalid')) . '</div>'
            . '<div class="xsa-grade-scroll"><table class="xsa-grade-grid" data-scale="' . $levelScale . '">'
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
            . '<p class="help-block">' . $this->e($this->txt('grd_q_grid_keys')) . ' ' . $this->e(sprintf($this->txt('pr_at_risk_count'), $atRisk)) . '</p>'
            . '<p><button type="submit" class="btn btn-primary" name="cmd[prSave]">' . $this->e($this->dic->language()->txt('save')) . '</button></p>'
            . '</form>';
    }

    private function save(): string
    {
        if (!$this->isPost()) {
            $this->redirect('prShow');
        }
        $entry = $this->entry();
        $levels = $this->levels();
        if ($levels === []) {
            $this->redirect('prShow');
        }
        $body = $this->dic->http()->request()->getParsedBody();
        $posted = is_array($body) && is_array($body[self::POSTVAR] ?? null) ? $body[self::POSTVAR] : [];
        $values = $this->repo->values($this->entryId);
        $errors = [];
        foreach ($this->repo->students($this->entryId) as $s) {
            $row = $posted[$s['id']] ?? null;
            if (!is_array($row) || !is_string($row['level'] ?? null)) {
                continue;
            }
            $name = $this->studentName($s);
            $stored = $values[$s['id']] ?? [];
            $value = trim($row['level']);
            $level = $value === '' ? null : RiskCalc::levelOf($value, $levels);
            if ($value !== '' && $level === null) {
                $errors[] = sprintf($this->txt('pr_matrix_error_cell'), $name, $this->txt('pr_level'), $value);
                $level = RiskCalc::studentLevel($stored, $entry->subjects, $levels);
            }
            $crosses = 0;
            $new = [RiskCalc::LEVEL => $level?->code ?? ''];
            foreach ($entry->subjects as $i => $subject) {
                $cell = is_string($row[$i] ?? null) ? trim($row[$i]) : '';
                if ($cell !== '' && !RiskCalc::isCross($cell)) {
                    $errors[] = sprintf($this->txt('pr_matrix_error_cell'), $name, $subject, $cell);
                    $cell = in_array($subject, RiskCalc::crossed($stored, $entry->subjects, $levels), true) ? RiskCalc::CROSS : '';
                }
                $new[$subject] = $cell !== '' ? RiskCalc::CROSS : '';
                $crosses += $cell !== '' ? 1 : 0;
            }
            if ($crosses > 0 && $level === null) {
                $errors[] = sprintf($this->txt('pr_matrix_error_no_level'), $name);
            }
            // the level is always written, so values entered before (codes per subject) are converted
            foreach ($new as $key => $code) {
                if ($code !== (string) ($stored[$key] ?? '') || ($key === RiskCalc::LEVEL && !array_key_exists($key, $stored))) {
                    $this->repo->setValue($this->entryId, $s['id'], $key, $code);
                }
            }
            // codes of subjects no longer in the conference stay untouched
        }
        $this->repo->save($entry);
        if ($errors !== []) {
            $this->message('failure', $this->e(sprintf($this->txt('pr_matrix_errors'), implode('; ', $errors))), true);
        } else {
            $this->message('success', $this->txt('pr_matrix_saved'), true);
        }
        $this->redirect('prShow');
    }
}
