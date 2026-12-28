<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Gui;

use SchoolAdministration\Modules\Grades\Data\GradeQuery;
use SchoolAdministration\Modules\Grades\Data\GradeScale;
use SchoolAdministration\Modules\Grades\GradeAccess;
use SchoolAdministration\School\Gui\ReturnTo;

/**
 * Tab "Noten" (enter grades like in Excel, arrow keys move between the
 * fields; js/grade_grid.js) and tab "Übersicht" (means, export as xlsx).
 */
final class GridGui extends GradesPage
{
    public const COMMANDS = ['grdShow', 'grdSave', 'grdOverview', 'grdExport', 'grdRemind'];
    private const POSTVAR = 'g';

    public function execute(string $command): string
    {
        return match ($command) {
            'grdSave' => $this->save(),
            'grdOverview' => $this->overview(),
            'grdExport' => $this->export(),
            'grdRemind' => $this->remind(),
            default => $this->grid(),
        };
    }

    /**
     * "Mich benachrichtigen, wenn alle Noten eingetragen sind": one mail
     * when the last grade comes; a grade deleted later allows it again.
     */
    private function checkComplete(GradeQuery $q): void
    {
        if (!$q->notifyComplete) {
            return;
        }
        $complete = $this->repo->members($this->entryId) !== [] && $this->repo->students($this->entryId) !== []
            && $this->repo->missingByMember($q) === [];
        if ($complete && !$q->completeNotified) {
            $q->completeNotified = (new \SchoolAdministration\Modules\Grades\GradeMailer($this->dic->database(), $this->plugin))
                ->complete($this->gui->getEntry(), $q, $this->gui->getRefId());
            $this->repo->save($q);
        } elseif (!$complete && $q->completeNotified) {
            $q->completeNotified = false;
            $this->repo->save($q);
        }
    }

    /** Missing pieces of the setup (lang keys), [] when the query can be filled in. */
    private function missing(GradeQuery $q): array
    {
        $missing = [];
        if ($q->columns === [] || ($q->useScale && $q->scale === [])) {
            $missing['grdSetup'] = 'grd_q_missing_columns';
        }
        if ($this->repo->students($this->entryId) === []) {
            $missing['grdStudents'] = 'grd_q_missing_students';
        }
        if ($this->repo->members($this->entryId) === []) {
            $missing['grdTeachers'] = 'grd_q_missing_teachers';
        }
        return $missing;
    }

    /** The name of the list, below it one line: class, kind, deadline. */
    private function facts(GradeQuery $q): string
    {
        $parts = [];
        if ($q->classTitle !== '') {
            $parts[] = sprintf($this->txt('grd_q_fact_class'), $q->classTitle);
        }
        $parts[] = $this->txt('grd_kind_' . $q->kind);
        if ($q->deadline !== null) {
            $parts[] = sprintf($this->txt('grd_q_fact_deadline'), date('d.m.Y', (int) strtotime($q->deadline)));
        }
        // the name of the list directly above its facts
        $title = trim((string) $this->gui->getEntry()->title);
        return ($title !== '' ? '<h3>' . $this->e($title) . '</h3>' : '')
            . '<p>' . $this->e(implode(' · ', $parts)) . '</p>';
    }

    // ---------------------------------------------------------------------
    // Enter grades
    // ---------------------------------------------------------------------

    private function grid(): string
    {
        $q = $this->query();
        $access = $this->access($q);
        $missing = $this->missing($q);
        $blocking = array_diff_key($missing, ['grdTeachers' => true]);
        if ($blocking !== [] || ($missing !== [] && $access->isOwner($this->userId))) {
            if (!$access->isOwner($this->userId)) {
                return $this->render($this->ui->messageBox()->info($this->txt('grd_q_not_ready')));
            }
            $buttons = [];
            $lines = '';
            foreach ($missing as $command => $key) {
                $lines .= '<li>' . $this->e($this->txt($key)) . '</li>';
                if ($command !== 'grdStudents') {
                    $buttons[] = $this->ui->button()->standard($this->txt($key . '_button'), $this->ctrl->getLinkTarget($this->gui, $command));
                } elseif (\ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())) {
                    // the students come from tab "Schüler*innen"
                    $buttons[] = $this->ui->button()->standard($this->txt($key . '_button'), ReturnTo::link($this->gui, 'classes_upload', 'grdShow'));
                }
            }
            $box = $this->render($this->ui->messageBox()->info($this->txt('grd_q_setup_first'))->withButtons($buttons));
            if ($blocking !== []) {
                return $this->intro('grd_q_info') . $box . '<ul>' . $lines . '</ul>';
            }
            $html = $box;
        } else {
            $html = '';
        }

        $editable = array_flip($access->editableColumns($this->userId));
        $perTeacher = $q->gradesPerTeacher();
        $showOthers = $access->mayOverview($this->userId) && $perTeacher;
        $seesOthers = $access->seesOthers($this->userId);
        $showMean = $q->showsMean() && $access->mayOverview($this->userId);
        $values = $this->repo->values($this->entryId);
        $me = $access->valueUser($this->userId);

        $head = '<th scope="col" class="xsa-name xsa-corner">' . $this->e($this->txt('grd_q_student')) . '</th>';
        foreach ($q->columns as $c) {
            $weight = $q->weighted && $c['weight'] !== 1.0 ? ' (×' . GradeScale::number($c['weight']) . ')' : '';
            $label = $this->e($c['title'] . $weight);
            $head .= '<th scope="col" class="xsa-vert" title="' . $label . '"><span>' . $label . '</span></th>';
        }
        if ($showMean) {
            $head .= '<th scope="col" class="xsa-vert"><span>' . $this->e($this->txt('grd_q_mean')) . '</span></th>';
        }
        $body = '';
        foreach ($this->repo->students($this->entryId) as $s) {
            $row = '<th scope="row" class="xsa-name">' . $this->e($this->studentName($s)) . '</th>';
            $byColumn = [];
            foreach ($q->columns as $c) {
                $cell = $values[$s['id']][$c['id']] ?? [];
                $byColumn[$c['id']] = array_values($cell);
                $own = (string) ($cell[$me] ?? '');
                $html2 = '';
                if (isset($editable[$c['id']])) {
                    $html2 .= '<input type="text" class="xsa-grade" size="2" maxlength="20" autocomplete="off" spellcheck="false"'
                        . ' name="' . self::POSTVAR . '[' . $s['id'] . '][' . $c['id'] . ']"'
                        . ' value="' . $this->e($own) . '" aria-label="' . $this->e($this->studentName($s) . ', ' . $c['title']) . '">';
                } elseif (!$perTeacher && $seesOthers) {
                    $html2 .= $this->e($own);
                }
                // not editable (other teachers' subjects): grey
                $class = isset($editable[$c['id']]) ? 'xsa-cell' : 'xsa-cell xsa-locked';
                $title = '';
                if ($showOthers) {
                    // other teachers' grades only on hover (the cell is too small); the overview shows them all
                    $others = array_diff_key($cell, [$me => true]);
                    if ($others !== []) {
                        $class .= ' xsa-others';
                        $title = ' title="' . $this->e(sprintf($this->txt('grd_q_others_hover'), implode(' ', $others))) . '"';
                    }
                }
                $attr = ' class="' . $class . '"' . $title;
                $row .= '<td' . $attr . '>' . $html2 . '</td>';
            }
            if ($showMean) {
                $mean = $q->studentMean($byColumn);
                $row .= '<td class="xsa-cell xsa-locked">' . ($mean !== null ? $this->e(GradeScale::number($mean)) : '') . '</td>';
            }
            $body .= '<tr>' . $row . '</tr>';
        }
        // only grades of the scale can be typed (checked in the browser, again on the server); no suggestion balloon
        $labels = [];
        foreach ($q->useScale ? $q->scale : [] as [$label]) {
            $labels[] = (string) $label;
        }
        $scaleAttr = $labels !== [] ? ' data-scale="' . $this->e((string) json_encode($labels, JSON_UNESCAPED_UNICODE)) . '"' : '';
        $this->dic->ui()->mainTemplate()->addJavaScript($this->plugin->getDirectory() . '/js/grade_grid.js');
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/css/grade_grid.css');
        $save = $editable !== []
            ? '<p><button type="submit" class="btn btn-primary" name="cmd[grdSave]">' . $this->e($this->dic->language()->txt('save')) . '</button></p>'
            : '';
        return $html . $this->intro($editable !== [] ? 'grd_q_enter_info' : 'grd_q_view_info') . $this->facts($q)
            . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'grdSave')) . '">'
            . '<div class="alert alert-danger xsa-grade-error" role="alert" hidden>' . $this->e($this->txt('grd_q_grid_invalid')) . '</div>'
            . '<div class="xsa-grade-scroll"><table class="xsa-grade-grid"' . $scaleAttr . '>'
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
            . ($editable !== [] ? '<p class="help-block">' . $this->e($this->txt('grd_q_grid_keys')) . '</p>' : '')
            . $save . '</form>';
    }

    private function save(): string
    {
        if (!$this->isPost()) {
            $this->redirect('grdShow');
        }
        $q = $this->query();
        $access = $this->access($q);
        $editable = array_flip($access->editableColumns($this->userId));
        $me = $access->valueUser($this->userId);
        $body = $this->dic->http()->request()->getParsedBody();
        $posted = is_array($body) && is_array($body[self::POSTVAR] ?? null) ? $body[self::POSTVAR] : [];
        $titles = [];
        foreach ($q->columns as $c) {
            $titles[$c['id']] = $c['title'];
        }
        $saved = 0;
        $errors = [];
        foreach ($this->repo->students($this->entryId) as $s) {
            $row = $posted[$s['id']] ?? null;
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $colId => $value) {
                $colId = (int) $colId;
                if (!isset($editable[$colId]) || !is_string($value)) {
                    continue;
                }
                $value = trim($value);
                $grade = $value === '' ? '' : $q->canonical($value);
                if ($grade === null) {
                    $errors[] = sprintf($this->txt('grd_q_error_cell'), $this->studentName($s), $titles[$colId] ?? '', $value);
                    continue;
                }
                $this->repo->setValue($this->entryId, $s['id'], $colId, $me, $grade);
                $saved++;
            }
        }
        $this->repo->touch($this->entryId);
        $this->checkComplete($q);
        if ($errors !== []) {
            $this->message('failure', $this->e(sprintf($this->txt('grd_q_errors'), implode('; ', $errors))), true);
        } else {
            $this->message('success', $this->txt('grd_q_grades_saved'), true);
        }
        $this->redirect('grdShow');
    }

    // ---------------------------------------------------------------------
    // Overview and export
    // ---------------------------------------------------------------------

    /**
     * Rows of the overview: header, one row per student (per column the
     * grade or the mean of all teachers with their count), means at the end.
     *
     * @return list<list<string>>
     */
    private function overviewRows(GradeQuery $q): array
    {
        $values = $this->repo->values($this->entryId);
        $header = [$this->txt('grd_q_student')];
        foreach ($q->columns as $c) {
            $header[] = $c['title'];
        }
        if ($q->showsMean()) {
            $header[] = $this->txt('grd_q_mean');
        }
        $rows = [$header];
        $columnNumbers = [];
        foreach ($this->repo->students($this->entryId) as $s) {
            $row = [$this->studentName($s)];
            $byColumn = [];
            foreach ($q->columns as $c) {
                $labels = array_values($values[$s['id']][$c['id']] ?? []);
                $byColumn[$c['id']] = $labels;
                $mean = $q->cellMean($labels);
                if ($mean !== null) {
                    $columnNumbers[$c['id']][] = [$mean, 1.0];
                }
                if (!$q->gradesPerTeacher() || count($labels) <= 1) {
                    $row[] = $labels[0] ?? '';
                } else {
                    $row[] = $mean !== null ? sprintf($this->txt('grd_q_mean_of'), GradeScale::number($mean), count($labels)) : implode(' ', $labels);
                }
            }
            if ($q->showsMean()) {
                $mean = $q->studentMean($byColumn);
                $row[] = $mean !== null ? GradeScale::number($mean) : '';
            }
            $rows[] = $row;
        }
        if ($q->showsMean()) {
            $row = [$this->txt('grd_q_mean_column')];
            foreach ($q->columns as $c) {
                $mean = \SchoolAdministration\Modules\Grades\Data\GradeTemplate::mean($columnNumbers[$c['id']] ?? [], false);
                $row[] = $mean !== null ? GradeScale::number($mean) : '';
            }
            $row[] = '';
            $rows[] = $row;
        }
        return $rows;
    }

    private function overview(): string
    {
        $q = $this->query();
        $access = $this->access($q);
        if (!$access->mayOverview($this->userId)) {
            $this->message('failure', $this->txt('grd_q_no_overview'), true);
            $this->redirect('grdShow');
        }
        $rows = $this->overviewRows($q);
        $head = array_shift($rows);
        $html = '<table class="table table-condensed table-striped"><thead><tr>';
        foreach ($head as $cell) {
            $html .= '<th scope="col">' . $this->e($cell) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $i => $cell) {
                $html .= $i === 0 ? '<th scope="row">' . $this->e($cell) . '</th>' : '<td>' . $this->e($cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        $export = $this->ui->button()->standard($this->txt('grd_q_export'), $this->ctrl->getLinkTarget($this->gui, 'grdExport'));
        return $this->intro('grd_q_overview_info') . $this->facts($q) . $this->progress($q, $access)
            . '<p>' . $this->render($export) . '</p><div class="table-responsive">' . $html . '</div>';
    }

    /** Owner only: who has entered how many grades. */
    private function progress(GradeQuery $q, GradeAccess $access): string
    {
        if (!$access->isOwner($this->userId)) {
            return '';
        }
        $values = $this->repo->values($this->entryId);
        $students = count($this->repo->students($this->entryId));
        $items = [];
        foreach ($this->repo->members($this->entryId) as $usrId => $columns) {
            $cols = $q->gradesPerTeacher() ? array_map(static fn(array $c): int => $c['id'], $q->columns) : $columns;
            $user = $q->gradesPerTeacher() ? $usrId : 0;
            $done = 0;
            foreach ($values as $byColumn) {
                foreach ($cols as $colId) {
                    if (isset($byColumn[$colId][$user])) {
                        $done++;
                    }
                }
            }
            $items[] = sprintf($this->txt('grd_q_progress_line'), $this->userName($usrId), $done, $students * count($cols));
        }
        if ($items === []) {
            return '';
        }
        $panel = $this->ui->panel()->standard($this->txt('grd_q_progress'), $this->ui->listing()->unordered(array_map(fn(string $i): string => $this->e($i), $items)));
        // "Jetzt erinnern": only those with grades missing, never a student in the mail
        if ($this->repo->missingMembers($q) !== []) {
            $reminded = $this->repo->reminded($this->entryId);
            $info = $reminded > 0 ? '<p>' . $this->e(sprintf($this->txt('grd_q_reminded_on'), date('d.m.Y H:i', $reminded))) . '</p>' : '';
            return $this->render($panel) . $info . '<p>' . $this->render($this->ui->button()->standard($this->txt('grd_q_remind'), $this->ctrl->getLinkTarget($this->gui, 'grdRemind'))) . '</p>';
        }
        return $this->render($panel);
    }

    private function remind(): string
    {
        $q = $this->query();
        $missing = $this->repo->missingByMember($q);
        if (\SchoolAdministration\Demo\Demo::isDemo($this->gui->getEntry()->objId)) {
            // demo data: as if sent, without a mail (user decision 2026-12-18)
            $this->repo->setReminded($this->entryId, time());
            $this->message('info', $this->txt('demo_mail_skipped'), true);
            $this->redirect('grdOverview');
        }
        $sent = $missing === [] ? [] : (new \SchoolAdministration\Modules\Grades\GradeMailer($this->dic->database(), $this->plugin))
            ->remind($this->userId, $this->gui->getEntry(), $q, $this->gui->getRefId(), $missing);
        if ($sent === []) {
            $this->message('failure', $this->txt('grd_q_remind_none'), true);
        } else {
            $this->repo->setReminded($this->entryId, time());
            $this->message('success', sprintf($this->txt('grd_q_remind_sent'), count($sent)), true);
        }
        $this->redirect('grdOverview');
    }

    private function export(): string
    {
        $q = $this->query();
        if (!$this->access($q)->mayOverview($this->userId)) {
            $this->redirect('grdShow');
        }
        $excel = new \ilExcel();
        $excel->addSheet($this->txt('mod_grades'));
        $rows = $this->overviewRows($q);
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $excel->setCell($r + 1, $c, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $excel->setBold('A1:' . $excel->getColumnCoord(max(0, count($rows[0] ?? []) - 1)) . '1');
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->gui->getEntry()->title) ?: 'Notenabfrage';
        $excel->sendToClient($name);
        exit;
    }
}
