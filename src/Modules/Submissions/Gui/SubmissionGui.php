<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Gui;

use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\Gui\IliasFilePicker;
use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\Absent\Data\Student;
use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Modules\Submissions\Data\Column;
use SchoolAdministration\Modules\Submissions\Data\SheetRepository;
use SchoolAdministration\Modules\Submissions\Data\Submission;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SbmMailer;
use SchoolAdministration\School\Gui\MissingBox;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\School\Gui\Sheet;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * The pages of a Klassengeschäft: "Abhaken" (a sheet like in Excel: one row
 * per student, the columns "Abhaken", "Text" or "Text ohne Erinnerung", "Jetzt erinnern",
 * "Drucken", "Als Excel herunterladen") and "Einrichten" (deadline,
 * columns, sheet, reminders, parents; a new one is announced with
 * "Speichern und Schüler*innen benachrichtigen").
 */
final class SubmissionGui
{
    public const SETUP_COMMANDS = ['sbmSetup', 'sbmSetupSave'];
    private const P_TICK = 'xsa_sbm_tick';
    private const P_NOTE = 'xsa_sbm_note';
    private const P_ROWS = 'xsa_sbm_rows';
    /** The state when the page was loaded: only cells changed on the page are saved (two teachers at once) */
    private const P_WAS_TICK = 'xsa_sbm_was_tick';
    private const P_WAS_NOTE = 'xsa_sbm_was_note';
    private const SHEET_NONE = 'none';
    private const SHEET_KEEP = 'keep';
    private const SHEET_UPLOAD = 'upload';
    private const SHEET_ILIAS = 'ilias';
    private const REMOVE_CONFIRM = 'remove_confirm';

    private \ILIAS\DI\Container $dic;
    private \ilCtrlInterface $ctrl;
    private \ILIAS\UI\Factory $ui;
    private SubmissionRepository $repo;
    private int $userId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ctrl = $DIC->ctrl();
        $this->ui = $DIC->ui()->factory();
        $this->repo = new SubmissionRepository($DIC->database());
        $this->userId = (int) $DIC->user()->getId();
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'sbmSave' => $this->saveTicks(),
            'sbmRemind' => $this->remind(),
            'sbmFile' => $this->deliverFile(),
            'sbmPrintForm' => $this->printForm()->getHTML(),
            'sbmPrint' => $this->printPage(),
            'sbmXlsx' => $this->xlsx(),
            'sbmSetup' => $this->setupForm()->getHTML(),
            'sbmSetupSave' => $this->saveSetup(),
            default => $this->show(),
        };
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function submission(): Submission
    {
        $entryId = $this->gui->getEntry()->id;
        $s = $this->repo->get($entryId);
        if ($s === null) {
            $s = new Submission($entryId, $this->userId, null, 3);
            $this->repo->save($s);
        }
        return $s;
    }

    private function objId(): int
    {
        return $this->gui->getEntry()->objId;
    }

    private function editor(): RecordEditor
    {
        return new RecordEditor($this->dic->database(), $this->objId(), $this->userId);
    }

    private function files(): ResourceFiles
    {
        return new ResourceFiles($this->dic->resourceStorage());
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function message(string $type, string $text): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
    }

    private function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $command);
        exit;
    }

    private static function date(?string $date): string
    {
        return $date !== null ? date('d.m.Y', (int) strtotime($date)) : '–';
    }

    private function userName(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
    }

    /** @return list<Student> students who still miss a tick */
    private function open(Submission $s): array
    {
        $columns = $this->repo->columns($s->entryId);
        $ticks = $this->repo->ticks($s->entryId);
        $texts = $this->repo->notes($s->entryId);
        return array_values(array_filter($this->editor()->students(), static fn(Student $st): bool => Column::missing($columns, $ticks, $texts, $st->id) !== []));
    }

    private static function name(Student $st): string
    {
        return trim($st->lastName() . ', ' . $st->firstName(), ', ');
    }

    /** @return list<Student> sorted by name */
    private function sortedStudents(): array
    {
        $students = $this->editor()->students();
        usort($students, static fn(Student $a, Student $b): int => strcoll(mb_strtolower(self::name($a)), mb_strtolower(self::name($b))));
        return $students;
    }

    // ---------------------------------------------------------------------
    // Abgaben: tick who has handed in
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $s = $this->submission();
        $html = Intro::html($this->plugin, 'sbm_list_info');
        $toolbar = $this->dic->toolbar();
        if ($s->sent === 0) {
            $box = $this->ui->messageBox()->info($this->txt('sbm_not_announced'))
                ->withButtons([$this->ui->button()->primary($this->txt('sbm_to_setup'), $this->ctrl->getLinkTarget($this->gui, 'sbmSetup'))]);
            $html .= $this->render($box);
        } elseif ($s->isOpen(date('Y-m-d')) && $this->open($s) !== []) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('sbm_remind'), $this->ctrl->getLinkTarget($this->gui, 'sbmRemind')));
        }
        $facts = [$this->txt('sbm_deadline') => self::date($s->deadline)];
        if ($s->fileRid !== '' && $this->files()->exists($s->fileRid)) {
            $facts[$this->txt('sbm_sheet')] = '<a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'sbmFile')) . '">'
                . $this->e($this->files()->getFileName($s->fileRid)) . '</a>';
        }
        $facts[$this->txt('sbm_reminders')] = $this->e($s->remindDays > 0 ? sprintf($this->txt('sbm_every_days'), $s->remindDays) : $this->txt('sbm_no_reminders'))
            . ($s->reminded > 0 ? ' ' . $this->e(sprintf($this->txt('sbm_last_reminded'), date('d.m.Y', $s->reminded))) : '');
        $html .= $this->render($this->ui->listing()->descriptive(array_map(fn(string $v) => $this->ui->legacy($v), $facts)));

        $students = $this->sortedStudents();
        if ($students === []) {
            return $html . MissingBox::students($this->gui, $this->plugin, 'sbmShow');
        }
        $toolbar->addComponent($this->ui->button()->standard($this->txt('sbm_print'), $this->ctrl->getLinkTarget($this->gui, 'sbmPrintForm')));
        $toolbar->addComponent($this->ui->button()->standard($this->txt('sbm_xlsx'), $this->ctrl->getLinkTarget($this->gui, 'sbmXlsx')));

        $columns = $this->repo->columns($s->entryId);
        $ticks = $this->repo->ticks($s->entryId);
        $notes = $this->repo->notes($s->entryId);
        $default = $this->txt('sbm_col_done');

        $head = '<th class="xsa-name xsa-corner">' . $this->e($this->txt('sbm_col_student')) . '</th>';
        foreach ($columns as $c) {
            $head .= '<th class="' . ($c->isCheck() ? 'xsa-sbm-checkhead' : 'xsa-sbm-notehead') . '">' . $this->e($c->label($default)) . '</th>';
        }

        $body = '';
        $done = 0;
        $open = array_fill_keys(array_map(static fn(Column $c): int => $c->id, $columns), 0);
        foreach ($students as $st) {
            $name = self::name($st);
            $row = '<th scope="row" class="xsa-name"><input type="hidden" name="' . self::P_ROWS . '[]" value="' . $st->id . '">' . $this->e($name) . '</th>';
            foreach ($columns as $c) {
                if ($c->isCheck()) {
                    $tick = $ticks[$c->id][$st->id] ?? null;
                    if ($tick === null) {
                        $open[$c->id]++;
                    }
                    $title = $tick !== null ? date('d.m.Y', $tick['done_at']) . ' – ' . $this->userName($tick['done_by']) : '';
                    $row .= '<td class="xsa-cell xsa-center xsa-sbm-check"' . ($title !== '' ? ' title="' . $this->e($title) . '"' : '') . '>'
                        . '<input type="checkbox" class="xsa-grade" name="' . self::P_TICK . '[' . $c->id . '][]" value="' . $st->id . '"'
                        . ($tick !== null ? ' checked' : '') . ' aria-label="' . $this->e($name . ', ' . $c->label($default)) . '">'
                        . ($tick !== null ? '<input type="hidden" name="' . self::P_WAS_TICK . '[' . $c->id . '][]" value="' . $st->id . '">' : '') . '</td>';
                } else {
                    if ($c->reminds() && trim($notes[$c->id][$st->id] ?? '') === '') {
                        $open[$c->id]++;
                    }
                    $row .= '<td class="xsa-cell xsa-sbm-note"><input type="text" class="xsa-grade" maxlength="1000" autocomplete="off"'
                        . ' name="' . self::P_NOTE . '[' . $c->id . '][' . $st->id . ']" value="' . $this->e($notes[$c->id][$st->id] ?? '') . '"'
                        . ' aria-label="' . $this->e($name . ', ' . $c->label($default)) . '">'
                        . '<input type="hidden" name="' . self::P_WAS_NOTE . '[' . $c->id . '][' . $st->id . ']" value="' . $this->e($notes[$c->id][$st->id] ?? '') . '"></td>';
                }
            }
            $done += Column::missing($columns, $ticks, $notes, $st->id) === [] ? 1 : 0;
            $body .= '<tr>' . $row . '</tr>';
        }
        $foot = '<th scope="row" class="xsa-name">' . $this->e($this->txt('sbm_still_open')) . '</th>';
        foreach ($columns as $c) {
            $foot .= '<td class="xsa-cell xsa-center">' . ($c->reminds() ? (string) $open[$c->id] : '') . '</td>';
        }

        Sheet::assets($this->plugin);
        $table = '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'sbmSave')) . '">'
            . '<div class="xsa-grade-scroll"><table class="xsa-grade-grid xsa-data-grid xsa-sbm-grid">'
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody><tfoot><tr>' . $foot . '</tr></tfoot></table></div>'
            . '<div class="xsa-sheet-actions"><button type="submit" name="cmd[sbmSave]" class="btn btn-primary">'
            . $this->e($this->dic->language()->txt('save')) . '</button></div></form>';
        $title = sprintf($this->txt('sbm_done_of'), $done, count($students));
        return $html . $this->render($this->ui->panel()->standard($title, $this->ui->legacy($table)));
    }

    private function saveTicks(): never
    {
        $s = $this->submission();
        $body = $this->dic->http()->request()->getParsedBody();
        $rows = array_map('intval', is_array($body[self::P_ROWS] ?? null) ? $body[self::P_ROWS] : []);
        $postedTicks = is_array($body[self::P_TICK] ?? null) ? $body[self::P_TICK] : [];
        $postedNotes = is_array($body[self::P_NOTE] ?? null) ? $body[self::P_NOTE] : [];
        $wasTicks = is_array($body[self::P_WAS_TICK] ?? null) ? $body[self::P_WAS_TICK] : [];
        $wasNotes = is_array($body[self::P_WAS_NOTE] ?? null) ? $body[self::P_WAS_NOTE] : [];
        $active = [];
        foreach ($this->editor()->students() as $st) {
            $active[$st->id] = true;
        }
        $ticks = $this->repo->ticks($s->entryId);
        $notes = $this->repo->notes($s->entryId);
        $changed = 0;
        foreach ($this->repo->columns($s->entryId) as $c) {
            if ($c->isCheck()) {
                $ticked = array_flip(array_map('intval', is_array($postedTicks[$c->id] ?? null) ? $postedTicks[$c->id] : []));
                $was = array_flip(array_map('intval', is_array($wasTicks[$c->id] ?? null) ? $wasTicks[$c->id] : []));
                foreach ($rows as $sid) {
                    // a cell not changed on this page stays as it is now (another teacher may have ticked it meanwhile)
                    if (!isset($active[$sid]) || isset($ticked[$sid]) === isset($was[$sid])) {
                        continue;
                    }
                    if (isset($ticked[$sid]) && !isset($ticks[$c->id][$sid])) {
                        $this->repo->tick($s->entryId, $c->id, $sid, $this->userId);
                        $changed++;
                    } elseif (!isset($ticked[$sid]) && isset($ticks[$c->id][$sid])) {
                        $this->repo->untick($s->entryId, $c->id, $sid);
                        $changed++;
                    }
                }
                continue;
            }
            $posted = is_array($postedNotes[$c->id] ?? null) ? $postedNotes[$c->id] : [];
            $was = is_array($wasNotes[$c->id] ?? null) ? $wasNotes[$c->id] : [];
            foreach ($rows as $sid) {
                if (!isset($active[$sid]) || !is_string($posted[$sid] ?? null)) {
                    continue;
                }
                $value = trim(mb_substr($posted[$sid], 0, 1000));
                $before = is_string($was[$sid] ?? null) ? trim($was[$sid]) : ($notes[$c->id][$sid] ?? '');
                if ($value !== $before && $value !== ($notes[$c->id][$sid] ?? '')) {
                    $this->repo->setNote($s->entryId, $c->id, $sid, $value, $this->userId);
                    $changed++;
                }
            }
        }
        $this->message($changed > 0 ? 'success' : 'info', $this->txt($changed > 0 ? 'sbm_saved' : 'sbm_nothing_changed'));
        $this->redirect('sbmShow');
    }

    // ---------------------------------------------------------------------
    // Drucken, Excel
    // ---------------------------------------------------------------------

    private function printForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'sbmPrint'));
        $form->setTarget('_blank');
        // the page stays: the button must work a second time
        $form->setPreventDoubleSubmission(false);
        $form->setTitle($this->txt('sbm_print'));
        $form->setDescription($this->txt('sbm_print_info'));
        $sign = new \ilCheckboxInputGUI($this->txt('sbm_print_sign'), 'sign');
        $sign->setInfo($this->txt('sbm_print_sign_info'));
        $form->addItem($sign);
        $empty = new \ilNumberInputGUI($this->txt('sbm_print_empty'), 'empty');
        $empty->setMinValue(0);
        $empty->setMaxValue(6);
        $empty->setSize(2);
        $empty->setValue('0');
        $empty->setInfo($this->txt('sbm_print_empty_info'));
        $form->addItem($empty);
        // no "Abbrechen": the form opens a new window (it would open the list there)
        $form->addCommandButton('sbmPrint', $this->txt('sbm_print_open'));
        return $form;
    }

    /** A page of its own for the browser's print (also "Als PDF speichern"). */
    private function printPage(): never
    {
        $s = $this->submission();
        $form = $this->printForm();
        $form->checkInput();
        $sign = (bool) $form->getInput('sign');
        $empty = max(0, min(6, (int) $form->getInput('empty')));
        $default = $this->txt('sbm_col_done');
        $columns = $this->repo->columns($s->entryId);
        $ticks = $this->repo->ticks($s->entryId);
        $notes = $this->repo->notes($s->entryId);
        $class = \ilObjSchoolAdministration::lookupClassTitle($this->objId());
        $title = $this->gui->getEntry()->title;

        $head = '<th class="name">' . $this->e($this->txt('sbm_col_student')) . '</th>';
        foreach ($columns as $c) {
            $head .= '<th>' . $this->e($c->label($default)) . '</th>';
        }
        if ($sign) {
            $head .= '<th class="sign">' . $this->e($this->txt('sbm_print_sign')) . '</th>';
        }
        $head .= str_repeat('<th class="blank"></th>', $empty);
        $body = '';
        foreach ($this->sortedStudents() as $i => $st) {
            $row = '<td class="num">' . ($i + 1) . '</td><td class="name">' . $this->e(self::name($st)) . '</td>';
            foreach ($columns as $c) {
                $row .= $c->isCheck()
                    ? '<td class="box">' . (isset($ticks[$c->id][$st->id]) ? '&#9745;' : '&#9744;') . '</td>'
                    : '<td>' . $this->e($notes[$c->id][$st->id] ?? '') . '</td>';
            }
            if ($sign) {
                $row .= '<td></td>';
            }
            $row .= str_repeat('<td></td>', $empty);
            $body .= '<tr>' . $row . '</tr>';
        }
        $meta = $this->txt('cm_class') . ': ' . $class . ' · ' . $this->txt('sbm_deadline') . ': ' . self::date($s->deadline)
            . ' · ' . sprintf($this->txt('sbm_print_date'), date('d.m.Y'));
        $html = '<!DOCTYPE html><html lang="' . $this->e($this->dic->user()->getLanguage()) . '"><head><meta charset="utf-8"><title>' . $this->e($title . ' – ' . $class) . '</title>'
            . '<style>body{font-family:Arial,Helvetica,sans-serif;font-size:11pt;margin:1.5cm}h1{font-size:15pt;margin:0 0 4px}p{margin:0 0 12px;color:#333}'
            . 'table{border-collapse:collapse}th,td{border:1px solid #444;padding:3px 8px;height:20px}th{background:#eee;font-weight:bold;text-align:center}'
            . 'td.name,th.name{text-align:left;white-space:nowrap}td.num{text-align:right;color:#666}td.box{text-align:center;font-size:14pt;padding:0 8px}'
            . 'th.sign{min-width:5cm}th.blank{min-width:2cm}tr{page-break-inside:avoid}@media print{body{margin:0}.noprint{display:none}}</style></head>'
            . '<body onload="window.print()"><h1>' . $this->e($title) . '</h1><p>' . $this->e($meta) . '</p>'
            . '<table><thead><tr><th></th>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></body></html>';
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($html)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /** The same table as xlsx: "x" for a tick, the notes as text. */
    private function xlsx(): never
    {
        $s = $this->submission();
        $default = $this->txt('sbm_col_done');
        $columns = $this->repo->columns($s->entryId);
        $ticks = $this->repo->ticks($s->entryId);
        $notes = $this->repo->notes($s->entryId);
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $this->gui->getEntry()->title), 0, 31));
        $header = [$this->txt('sbm_col_lastname'), $this->txt('sbm_col_firstname')];
        foreach ($columns as $c) {
            $header[] = $c->label($default);
        }
        $rows = [$header];
        foreach ($this->sortedStudents() as $st) {
            $row = [$st->lastName(), $st->firstName()];
            foreach ($columns as $c) {
                $row[] = $c->isCheck() ? (isset($ticks[$c->id][$st->id]) ? 'x' : '') : ($notes[$c->id][$st->id] ?? '');
            }
            $rows[] = $row;
        }
        foreach ($rows as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle([1, 1, count($header), 1])->getFont()->setBold(true);
        $sheet->freezePane('C2');
        foreach (range(1, count($header)) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_sbm');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $file = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $this->gui->getEntry()->title . ' ' . \ilObjSchoolAdministration::lookupClassTitle($this->objId())) ?: $this->txt('mod_submissions');
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::asciiName(trim($file)) . '.xlsx"; filename*=UTF-8\'\'' . rawurlencode(trim($file) . '.xlsx'))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /** "Jetzt erinnern": only who has not handed in. */
    private function remind(): never
    {
        $s = $this->submission();
        if (\SchoolAdministration\Demo\Demo::isDemo($this->objId())) {
            // demo data: as if sent, without a mail (user decision 2026-12-18)
            $s->reminded = time();
            $this->repo->save($s);
            $this->message('info', $this->plugin->txt('demo_mail_skipped'));
            $this->redirect('sbmShow');
        }
        $result = $s->sent > 0 && $s->isOpen(date('Y-m-d')) ? $this->mail('remind', $s) : null;
        if (self::delivered($result)) {
            $s->reminded = time();
            $this->repo->save($s);
        }
        $this->report($result, 'sbm_reminded');
        $this->redirect('sbmShow');
    }

    /**
     * Sends a mail of the kind to everybody who has not handed in.
     *
     * @return array{students: int, parents: int, no_account: int, no_parent_mail: int}|null null: nothing sent
     */
    private function mail(string $kind, Submission $s): ?array
    {
        $editor = $this->editor();
        $file = $s->fileRid !== '' ? $this->files() : null;
        return (new SbmMailer($this->dic->database(), $this->plugin))->sendToOpen(
            $kind,
            $this->userId,
            $this->gui->getEntry()->title,
            $s,
            $this->objId(),
            $this->gui->getRefId(),
            $editor->students(),
            $editor->map(),
            $this->repo->columns($s->entryId),
            $this->repo->ticks($s->entryId),
            $this->repo->notes($s->entryId),
            $file?->getFileName($s->fileRid) ?? '',
            $file?->getContent($s->fileRid) ?? ''
        );
    }

    /** At least one mail went out. */
    private static function delivered(?array $result): bool
    {
        return $result !== null && $result['students'] + $result['parents'] > 0;
    }

    /** File name for old browsers: umlauts spelled out, other characters dropped. */
    private static function asciiName(string $name): string
    {
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        return (string) preg_replace('/[^A-Za-z0-9 ._-]+/', '', $name);
    }

    /** One message: how many got the mail, and who could not get it. */
    private function report(?array $result, string $key): void
    {
        if ($result === null) {
            // nothing wrong: nobody open can get a mail
            $link = \ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())
                ? ' <a href="' . $this->e(ReturnTo::link($this->gui, 'accounts_show', 'sbmShow')) . '">' . $this->e($this->txt('acc_box_button')) . '</a>'
                : '';
            $this->message('info', $this->txt('sbm_nobody') . $link);
            return;
        }
        if (!self::delivered($result)) {
            $this->message('failure', $this->txt('sbm_mail_failed'));
            return;
        }
        $text = sprintf($this->txt($key), $result['students'], $result['parents']);
        if ($result['no_account'] > 0) {
            $text .= ' ' . sprintf($this->txt('sbm_report_no_account'), $result['no_account']);
        }
        if ($result['no_parent_mail'] > 0) {
            $text .= ' ' . sprintf($this->txt('sbm_report_no_parent_mail'), $result['no_parent_mail']);
        }
        if ($result['failed'] > 0) {
            $this->message('failure', $text . ' ' . $this->txt('sbm_mail_failed'));
            return;
        }
        $this->message('success', $text);
    }

    private function deliverFile(): never
    {
        $s = $this->submission();
        $this->files()->deliver($s->fileRid);
        $this->redirect('sbmShow');
    }

    // ---------------------------------------------------------------------
    // Einrichten
    // ---------------------------------------------------------------------

    /** @param list<array{title: string, count: int}> $removed columns with entries about to be deleted (asked first) */
    private function setupForm(array $removed = []): \ilPropertyFormGUI
    {
        $s = $this->submission();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'sbmSetupSave'));
        $form->setTitle($this->txt('sbm_tab_setup'));
        $form->setDescription($this->txt('sbm_setup_info'));
        $form->setMultipart(true);

        $deadline = new \ilDateTimeInputGUI($this->txt('sbm_deadline'), 'deadline');
        $deadline->setRequired(true);
        $deadline->setInfo($this->txt('sbm_deadline_info'));
        if ($s->deadline !== null) {
            $deadline->setDate(new \ilDate($s->deadline, IL_CAL_DATE));
        }
        $form->addItem($deadline);

        $columns = new ColumnWizardInputGUI($this->plugin, $this->txt('sbm_columns'), 'columns');
        $columns->setInfo($this->txt('sbm_columns_info'));
        $columns->setRequired(true);
        $columns->setColumns($this->repo->columns($s->entryId));
        $columns->setEntryCounts($this->repo->entryCounts($s->entryId));
        $form->addItem($columns);
        if ($removed !== []) {
            // "Rückfrage" before columns with ticks or texts are deleted (user decision 2026-12-18)
            $list = implode(', ', array_map(fn(array $r): string => sprintf($this->txt('sbm_col_remove_item'), $r['title'], $r['count']), $removed));
            $columns->setAlert(sprintf($this->txt('sbm_col_remove_warn'), Html::e($list)));
            $confirm = new \ilCheckboxInputGUI($this->txt('sbm_col_remove_confirm'), self::REMOVE_CONFIRM);
            $confirm->setInfo($this->txt('sbm_col_remove_confirm_info'));
            $form->addItem($confirm);
        }

        $sheet = new \ilRadioGroupInputGUI($this->txt('sbm_sheet'), 'sheet');
        $sheet->setInfo($this->txt('sbm_sheet_info'));
        $sheet->addOption(new \ilRadioOption($this->txt('sbm_sheet_none'), self::SHEET_NONE));
        if ($s->fileRid !== '' && $this->files()->exists($s->fileRid)) {
            $sheet->addOption(new \ilRadioOption(sprintf($this->txt('sbm_sheet_keep'), Html::e($this->files()->getFileName($s->fileRid))), self::SHEET_KEEP));
            $sheet->setValue(self::SHEET_KEEP);
        } else {
            $sheet->setValue(self::SHEET_NONE);
        }
        foreach ((new SheetRepository($this->dic->database()))->all() as $template) {
            if ($template['file_rid'] !== '') {
                $sheet->addOption(new \ilRadioOption(sprintf($this->txt('sbm_sheet_template'), Html::e($template['title'])), 't' . $template['id']));
            }
        }
        $upload = new \ilRadioOption($this->txt('sbm_sheet_upload'), self::SHEET_UPLOAD);
        $file = new \ilFileInputGUI($this->txt('sbm_sheet_file'), 'sheet_file');
        $file->setSuffixes(SheetRepository::EXTENSIONS);
        $file->setRequired(true);
        $upload->addSubItem($file);
        $sheet->addOption($upload);
        $ilias = new \ilRadioOption($this->txt('sbm_sheet_ilias'), self::SHEET_ILIAS);
        $ilias->addSubItem(IliasFilePicker::input($this->plugin, $form, $this->txt('sbm_sheet_ilias_file'), $this->txt('sbm_sheet_ilias_info')));
        $sheet->addOption($ilias);
        $form->addItem($sheet);

        $remind = new \ilNumberInputGUI($this->txt('sbm_remind_days'), 'remind_days');
        $remind->setMinValue(0);
        $remind->setMaxValue(60);
        $remind->setSize(3);
        $remind->setSuffix($this->txt('sbm_days'));
        $remind->setInfo($this->txt('sbm_remind_days_info'));
        $remind->setValue((string) $s->remindDays);
        $form->addItem($remind);

        $parents = new \ilCheckboxInputGUI($this->txt('sbm_parents'), 'parents');
        $parents->setInfo($this->txt('sbm_parents_info'));
        $parents->setChecked($s->parents);
        $form->addItem($parents);

        $form->addCommandButton('sbmSetupSave', $this->txt($s->sent === 0 ? 'sbm_save_announce' : 'sbm_save'));
        return $form;
    }

    private function saveSetup(): string
    {
        $s = $this->submission();
        $form = $this->setupForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $date = $form->getItemByPostVar('deadline')->getDate();
        $s->deadline = $date instanceof \ilDateTime ? $date->get(IL_CAL_DATE) : $s->deadline;
        $s->remindDays = max(0, (int) $form->getInput('remind_days'));
        $s->parents = (bool) $form->getInput('parents');
        $rows = $form->getItemByPostVar('columns')->getInput();
        $removed = $this->repo->removedWithEntries($s->entryId, $rows, $this->txt('sbm_col_done'));
        if ($removed !== [] && !$this->dic->http()->wrapper()->post()->has(self::REMOVE_CONFIRM)) {
            $form = $this->setupForm($removed);
            $form->setValuesByPost();
            return $form->getHTML();
        }

        $choice = (string) $form->getInput('sheet');
        $files = $this->files();
        if ($choice === self::SHEET_NONE && $s->fileRid !== '') {
            $files->remove($s->fileRid);
            $s->fileRid = '';
        } elseif (str_starts_with($choice, 't')) {
            $template = (new SheetRepository($this->dic->database()))->get((int) substr($choice, 1));
            if ($template !== null && $template['file_rid'] !== '') {
                // a copy: a later change in the administration never changes what was sent
                $old = $s->fileRid;
                $s->fileRid = $files->copy($template['file_rid']);
                if ($old !== '') {
                    $files->remove($old);
                }
            }
        } elseif ($choice === self::SHEET_UPLOAD) {
            $upload = $this->dic->upload();
            if (!$upload->hasBeenProcessed()) {
                $upload->process();
            }
            $result = null;
            foreach ($upload->getResults() as $candidate) {
                if ($candidate->isOK() && SheetRepository::allowed($candidate->getName())) {
                    $result = $candidate;
                    break;
                }
            }
            if ($result === null) {
                $form->getItemByPostVar('sheet_file')->setAlert($this->txt('sbm_sheet_missing'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $old = $s->fileRid;
            $s->fileRid = $this->dic->resourceStorage()->manage()->upload($result, new ConfigStakeholder())->serialize();
            if ($old !== '') {
                $files->remove($old);
            }
        } elseif ($choice === self::SHEET_ILIAS) {
            try {
                $copy = (new IliasTemplateSource($this->dic))->copyFile(IliasFilePicker::selectedRefId($form), [SheetRepository::class, 'allowed']);
            } catch (\Throwable) {
                $form->getItemByPostVar(IliasFilePicker::POSTVAR)->setAlert($this->txt('sbm_sheet_ilias_invalid'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $old = $s->fileRid;
            $s->fileRid = $copy['rid'];
            if ($old !== '') {
                $files->remove($old);
            }
        }
        $this->repo->saveColumns($s->entryId, $rows);
        $this->repo->save($s);

        if ($s->sent === 0 && \SchoolAdministration\Demo\Demo::isDemo($this->objId())) {
            $s->sent = time();
            $this->repo->save($s);
            $this->message('info', $this->plugin->txt('demo_mail_skipped'));
            $this->redirect('sbmShow');
        }
        if ($s->sent === 0) {
            // a new submission is announced at once
            $result = $this->mail('new', $s);
            if (self::delivered($result)) {
                $s->sent = time();
                $this->repo->save($s);
            }
            $this->report($result, 'sbm_announced');
            $this->redirect('sbmShow');
        }
        $this->message('success', $this->txt('sbm_setup_saved'));
        $this->redirect('sbmShow');
    }
}
