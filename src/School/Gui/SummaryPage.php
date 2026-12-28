<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\SummaryRepository;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Übersicht › Zusammenfassung (user decisions 2026-12-18): a sheet like in
 * Excel, the active students on the left; first the grey columns the
 * plugin fills itself (SummaryAuto, read only), then own column headings
 * with a free text in every cell. Every teacher of the object writes (one
 * "Speichern"; only cells changed on the page are saved, so two teachers
 * do not overwrite each other); who changed a cell last and when shows on
 * pointing at it. Columns are added, renamed, moved and deleted by the
 * class teachers and the school management (deleting a column with texts
 * asks first).
 */
final class SummaryPage
{
    public const COMMANDS = ['showSummary', 'saveSummary', 'sumColumns', 'sumAddCol', 'sumCreateCol', 'sumEditCol', 'sumUpdateCol', 'sumMoveLeft', 'sumConfirmDelete', 'sumDelete'];
    /** Commands only for class teachers and the school management. */
    private const MANAGE = ['sumColumns', 'sumAddCol', 'sumCreateCol', 'sumEditCol', 'sumUpdateCol', 'sumMoveLeft', 'sumConfirmDelete', 'sumDelete'];
    private const NS = 'xsa_sumcol';
    private const PARAM = 'xsa_sum_col';
    private const P_ROWS = 'xsa_sum_rows';
    private const P_CELL = 'xsa_sum_cell';
    private const P_WAS = 'xsa_sum_was';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;

    public function __construct(private readonly \ilObjSchoolAdministrationGUI $gui, private readonly \ilSchoolAdministrationPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
    }

    public function execute(string $cmd): string
    {
        if (in_array($cmd, self::MANAGE, true) && !$this->mayManage()) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->ctrl->redirect($this->gui, 'showSummary');
        }
        return match ($cmd) {
            'saveSummary' => $this->save(),
            'sumColumns' => $this->columnList(),
            'sumAddCol' => $this->columnForm(null)->getHTML(),
            'sumCreateCol' => $this->saveColumn(null),
            'sumEditCol' => $this->columnForm($this->requestedColumn())->getHTML(),
            'sumUpdateCol' => $this->saveColumn($this->requestedColumn()),
            'sumMoveLeft' => $this->moveLeft(),
            'sumConfirmDelete' => $this->confirmDelete(),
            'sumDelete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function objId(): int
    {
        return $this->gui->getModuleObjId();
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function lng(string $key): string
    {
        return $this->dic->language()->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function repo(): SummaryRepository
    {
        return new SummaryRepository($this->dic->database(), $this->objId());
    }

    private function mayManage(): bool
    {
        return EventsTab::mayManage($this->gui->getModuleRefId(), $this->objId(), $this->userId());
    }

    /** @return list<Student> active students, sorted by name */
    private function students(): array
    {
        return (new RecordEditor($this->dic->database(), $this->objId(), $this->userId()))->students();
    }

    private static function name(Student $s): string
    {
        return trim($s->lastName() . ', ' . $s->firstName(), ', ');
    }

    private function userName(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
        return $name !== '' ? $name : $this->txt('poll_unknown_person');
    }

    private function link(string $cmd, int $colId = 0): string
    {
        if ($colId > 0) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $colId);
        }
        $link = $this->ctrl->getLinkTarget($this->gui, $cmd);
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $link;
    }

    // ---------------------------------------------------------------------
    // Sheet
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'sum_info');
        $columns = $this->repo()->columns();
        $manage = $this->mayManage();
        $add = $this->ui->button()->primary($this->txt('sum_add_col'), $this->link('sumAddCol'));
        $students = $this->students();
        if ($students === []) {
            return $html . MissingBox::box(
                $this->plugin,
                'stu_none',
                \ilSchoolAdministrationManageGUI::mayUse($this->gui->getModuleRefId())
                    ? $this->ctrl->getLinkTargetByClass(\ilSchoolAdministrationManageGUI::class, 'classes_upload') : null
            );
        }
        // the columns the plugin fills itself (grey, read only), before the own ones
        $auto = (new \SchoolAdministration\School\SummaryAuto(
            $this->dic->database(),
            $this->plugin,
            $this->objId(),
            $this->gui->getModuleRefId(),
            $this->userId(),
            $manage
        ))->columns($students);
        if ($columns === [] && $auto === []) {
            $box = $this->ui->messageBox()->info($this->txt($manage ? 'sum_no_columns_manage' : 'sum_no_columns'));
            return $html . $this->render($manage ? $box->withButtons([$add]) : $box);
        }
        if ($manage) {
            $toolbar = $this->dic->toolbar();
            $toolbar->addComponent($this->ui->button()->standard($this->txt('sum_add_col'), $this->link('sumAddCol')));
            $toolbar->addComponent($this->ui->button()->standard($this->txt('sum_edit_cols'), $this->link('sumColumns')));
        }
        $cells = $this->repo()->cells();
        $head = '<th class="xsa-name xsa-corner">' . $this->e($this->txt('sbm_col_student')) . '</th>';
        $grey = 'background-color:#f2f2f2';
        foreach ($auto as $a) {
            $head .= '<th class="xsa-sbm-notehead" style="' . $grey . '" title="' . $this->e($this->txt('sum_auto_hint')) . '">' . $this->e($a['title']) . '</th>';
        }
        foreach ($columns as $title) {
            $head .= '<th class="xsa-sbm-notehead">' . $this->e($title) . '</th>';
        }
        $body = '';
        foreach ($students as $st) {
            $name = self::name($st);
            $row = '<th scope="row" class="xsa-name"><input type="hidden" name="' . self::P_ROWS . '[]" value="' . $st->id . '">' . $this->e($name) . '</th>';
            foreach ($auto as $a) {
                $row .= '<td class="xsa-cell xsa-text" style="' . $grey . '">' . $this->e($a['cells'][$st->id] ?? '') . '</td>';
            }
            foreach ($columns as $colId => $title) {
                $cell = $cells[$colId][$st->id] ?? null;
                $text = $cell['text'] ?? '';
                $tip = $cell !== null ? $this->userName($cell['by']) . ', ' . date('d.m.Y H:i', $cell['at']) : '';
                $row .= '<td class="xsa-cell xsa-sbm-note"' . ($tip !== '' ? ' title="' . $this->e($tip) . '"' : '') . '>'
                    . '<input type="text" class="xsa-grade" maxlength="1000" autocomplete="off"'
                    . ' name="' . self::P_CELL . '[' . $colId . '][' . $st->id . ']" value="' . $this->e($text) . '"'
                    . ' aria-label="' . $this->e($name . ', ' . $title) . '">'
                    . '<input type="hidden" name="' . self::P_WAS . '[' . $colId . '][' . $st->id . ']" value="' . $this->e($text) . '"></td>';
            }
            $body .= '<tr>' . $row . '</tr>';
        }
        Sheet::assets($this->plugin);
        $table = '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'saveSummary')) . '">'
            . '<div class="xsa-grade-scroll"><table class="xsa-grade-grid xsa-data-grid xsa-sbm-grid">'
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
            . ($columns !== [] ? '<div class="xsa-sheet-actions"><button type="submit" name="cmd[saveSummary]" class="btn btn-primary">'
            . $this->e($this->lng('save')) . '</button></div>' : '') . '</form>';
        return $html . $this->render($this->ui->panel()->standard($this->txt('ov_sub_summary'), $this->ui->legacy($table)));
    }

    private function save(): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $rows = array_map('intval', is_array($body[self::P_ROWS] ?? null) ? $body[self::P_ROWS] : []);
        $posted = is_array($body[self::P_CELL] ?? null) ? $body[self::P_CELL] : [];
        $was = is_array($body[self::P_WAS] ?? null) ? $body[self::P_WAS] : [];
        $active = [];
        foreach ($this->students() as $st) {
            $active[$st->id] = true;
        }
        $repo = $this->repo();
        $cells = $repo->cells();
        $changed = 0;
        foreach (array_keys($repo->columns()) as $colId) {
            $values = is_array($posted[$colId] ?? null) ? $posted[$colId] : [];
            $before = is_array($was[$colId] ?? null) ? $was[$colId] : [];
            foreach ($rows as $sid) {
                if (!isset($active[$sid]) || !is_string($values[$sid] ?? null)) {
                    continue;
                }
                $value = trim(mb_substr($values[$sid], 0, 1000));
                $shown = is_string($before[$sid] ?? null) ? trim($before[$sid]) : ($cells[$colId][$sid]['text'] ?? '');
                // a cell not changed on this page stays as it is now (another teacher may have written meanwhile)
                if ($value !== $shown && $value !== ($cells[$colId][$sid]['text'] ?? '')) {
                    $repo->setCell($colId, $sid, $value, $this->userId());
                    $changed++;
                }
            }
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('sum_saved'), $changed), true);
        $this->ctrl->redirect($this->gui, 'showSummary');
    }

    // ---------------------------------------------------------------------
    // Columns (class teachers, school management)
    // ---------------------------------------------------------------------

    private function requestedColumn(): int
    {
        $id = ListTable::getRequestedId(self::NS);
        if ($id <= 0) {
            $query = $this->dic->http()->wrapper()->query();
            $id = $query->has(self::PARAM) ? $query->retrieve(self::PARAM, $this->dic->refinery()->kindlyTo()->int()) : 0;
        }
        if (!array_key_exists($id, $this->repo()->columns())) {
            $this->ctrl->redirect($this->gui, 'sumColumns');
        }
        return $id;
    }

    private function columnList(): string
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->primary($this->txt('sum_add_col'), $this->link('sumAddCol')));
        $this->dic->tabs()->setBackTarget($this->txt('ov_sub_summary'), $this->link('showSummary'));
        $records = [];
        $i = 0;
        foreach ($this->repo()->columns() as $id => $title) {
            $records[] = [
                'id' => (string) $id,
                'data' => [
                    'title' => ListTable::text($title),
                    'filled' => ListTable::text((string) $this->repo()->filled($id)),
                ],
                'sort' => ['title' => sprintf('%05d', $i)],
                'disabled' => $i === 0 ? ['left'] : [],
            ];
            $i++;
        }
        $column = $this->ui->table()->column();
        return Intro::html($this->plugin, 'sum_cols_info') . (new ListTable('xsa_sum_cols', $this->txt('sum_edit_cols'), [
            'title' => $column->text($this->txt('sum_col_title')),
            'filled' => $column->text($this->txt('sum_col_filled')),
        ], $records, 100))
            ->withRowAction('edit', $this->txt('sum_rename'), $this->link('sumEditCol'), self::NS)
            ->withRowAction('left', $this->txt('sum_move_left'), $this->link('sumMoveLeft'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('sumConfirmDelete'), self::NS)
            ->render();
    }

    private function columnForm(?int $colId): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        if ($colId !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $colId);
        }
        $form->setFormAction($this->ctrl->getFormAction($this->gui, $colId === null ? 'sumCreateCol' : 'sumUpdateCol'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $form->setTitle($this->txt($colId === null ? 'sum_add_col' : 'sum_rename'));
        $title = new \ilTextInputGUI($this->txt('sum_col_title'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(255);
        $title->setInfo($this->txt('sum_col_title_info'));
        $title->setValue($colId !== null ? ($this->repo()->columns()[$colId] ?? '') : '');
        $form->addItem($title);
        $form->addCommandButton($colId === null ? 'sumCreateCol' : 'sumUpdateCol', $this->lng('save'));
        $form->addCommandButton($colId === null ? 'showSummary' : 'sumColumns', $this->lng('cancel'));
        return $form;
    }

    private function saveColumn(?int $colId): string
    {
        $form = $this->columnForm($colId);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $title = trim((string) $form->getInput('title'));
        if ($colId === null) {
            $this->repo()->addColumn($title);
        } else {
            $this->repo()->renameColumn($colId, $title);
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('sum_col_saved'), true);
        $this->ctrl->redirect($this->gui, $colId === null ? 'showSummary' : 'sumColumns');
    }

    private function moveLeft(): never
    {
        $this->repo()->moveLeft($this->requestedColumn());
        $this->ctrl->redirect($this->gui, 'sumColumns');
    }

    private function confirmDelete(): string
    {
        $colId = $this->requestedColumn();
        $filled = $this->repo()->filled($colId);
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'sumDelete'));
        $confirm->setHeaderText($filled > 0 ? sprintf($this->txt('sum_delete_confirm_texts'), $filled) : $this->txt('sum_delete_confirm'));
        $confirm->addItem(self::PARAM, (string) $colId, $this->e($this->repo()->columns()[$colId] ?? ''));
        $confirm->setConfirm($this->lng('delete'), 'sumDelete');
        $confirm->setCancel($this->lng('cancel'), 'sumColumns');
        return $confirm->getHTML();
    }

    private function delete(): never
    {
        // the confirmation posts "xsa_sum_col[]"
        $body = $this->dic->http()->request()->getParsedBody();
        $raw = is_array($body) ? ($body[self::PARAM] ?? null) : null;
        $id = (int) (is_array($raw) ? ($raw[0] ?? 0) : ($raw ?? 0));
        if ($id > 0) {
            $this->repo()->deleteColumn($id);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('sum_col_deleted'), true);
        }
        $this->ctrl->redirect($this->gui, 'sumColumns');
    }
}
