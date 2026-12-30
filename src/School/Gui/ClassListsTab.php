<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\ListUpload;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\ClassListImport;
use SchoolAdministration\School\ClassListRepository;
use SchoolAdministration\Pdf\PdfTable;
use SchoolAdministration\School\Record;
use SchoolAdministration\School\StudentReport;
use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Verwaltung › Klassenstammdaten: the students of the ONE class of this
 * object (field "Klasse" of the object), exported from the school
 * administration program (CSV or xlsx, with the prompt for the user's own
 * AI) and used by the modules. The file is read with a format of the
 * administration (chosen or detected). An upload is shown first (new /
 * updated / missing) and only saved with "Übernehmen". Nobody is ever
 * removed by an upload; students missing in the file are archived by hand.
 */
final class ClassListsTab extends ConfigTab
{
    use ListUpload;
    use SingleView;

    private const NS_STUDENT = 'xsa_stu';
    public const PARAM_STUDENT = 'xsa_stu_id';
    /** Session key of a checked upload waiting for "Übernehmen" (path of a temp file). */
    private const PENDING = 'xsa_cls_pending';

    public function getId(): string
    {
        return 'classes';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'upload' => $this->uploadPage(),
            'import' => $this->import(),
            'apply' => $this->apply(),
            'cancel' => $this->cancel(),
            'edit' => $this->editPage(),
            'report' => $this->reportPage(),
            'reportPdf' => $this->reportPdf(),
            'save', 'saveNext' => $this->saveStudent($action),
            'archive' => $this->archive(true),
            'restore' => $this->archive(false),
            'archived' => $this->show(true),
            'mail' => $this->mail(false),
            'mailAll' => $this->mail(true),
            'checkMembers' => $this->checkMembers(),
            default => $this->show(),
        };
    }

    /** Sub tab of "Schüler*innen" an action belongs to. */
    public static function subTabOf(string $action): string
    {
        return match ($action) {
            'upload', 'import', 'apply', 'cancel' => 'upload',
            'archived', 'restore' => 'archived',
            default => 'overview',
        };
    }

    private function repo(): ClassListRepository
    {
        return new ClassListRepository($this->dic->database(), $this->gui->getSchoolObjId());
    }

    /** The class of this object ('' if the field "Klasse" is still empty). */
    private function classTitle(): string
    {
        return \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId());
    }

    // ---------------------------------------------------------------------
    // The students of the class
    // ---------------------------------------------------------------------

    /** "Übersicht": the active students; "Ausgeschieden": the archived ones (never deleted). */
    private function show(bool $archivedOnes = false): string
    {
        $html = Intro::html($this->plugin, $archivedOnes ? 'cls_archived_info' : 'cls_info');
        $title = $this->classTitle();
        $upload = $this->ui->button()->standard($this->txt('cls_upload'), $this->link('upload'));
        $class = $this->repo()->ownClass();
        if ($class === null) {
            return $html . $this->render($this->ui->messageBox()->info(sprintf($this->txt('cls_none'), $this->e($title)))->withButtons([$upload]));
        }
        if ($archivedOnes) {
            // a sheet like in Excel (user decision 2026-12-17)
            return (new GridTab($this->gui, $this->plugin))->execute('archivedList');
        }
        return $html . $this->summary();
    }

    /**
     * "Übersicht" (user decision 2026-12-17): every active student at a
     * glance as a narrow sheet like Excel; the data are changed in "Daten". Planned:
     * a column "Was liegt an?" filled by the modules.
     */
    private function summary(): string
    {
        $students = $this->editor()->students();
        if ($students === []) {
            return $this->info($this->txt('gap_no_students'));
        }
        $map = $this->editor()->map();
        $today = new \DateTimeImmutable('today');
        $classes = array_unique(array_filter(array_map(static fn($s): string => Record::value($s->row, $map, 'class'), $students)));
        [$membership, $membershipHint] = $this->membership($students, $map);
        // a narrow sheet like in Excel (user decision 2026-12-17), sorted by name; the name opens "Alle Angaben"
        $rows = [];
        foreach ($students as $s) {
            $minor = $s->isMinorOn($today);
            $cells = [];
            if (count($classes) > 1) {
                $cells['class'] = ['value' => Record::value($s->row, $map, 'class'), 'center' => true];
            }
            $cells['adult'] = ['value' => $minor === null ? '–' : $this->lng($minor ? 'no' : 'yes'), 'center' => true];
            $cells['member'] = ['value' => '', 'html' => $membership[$s->id], 'center' => true];
            $this->ctrl->setParameter($this->gui, self::PARAM_STUDENT, $s->id);
            $link = $this->link('edit');
            $this->ctrl->setParameter($this->gui, self::PARAM_STUDENT, null);
            $rows[] = ['id' => (string) $s->id, 'name' => trim($s->lastName() . ', ' . $s->firstName(), ', '), 'link' => $link, 'cells' => $cells];
        }
        usort($rows, static fn(array $a, array $b): int => strcoll(mb_strtolower($a['name']), mb_strtolower($b['name'])));
        ListTable::rememberOrder('xsa_class_students', array_map(static fn(array $r): string => $r['id'], $rows));
        $columns = [];
        if (count($classes) > 1) {
            $columns['class'] = $this->txt('abs_col_class');
        }
        $columns['adult'] = $this->txt('cls_col_adult');
        $columns['member'] = $this->txt('cls_col_member_' . $this->accounts()->sourceType());
        Sheet::assets($this->plugin);
        return '<h3>' . $this->e(sprintf($this->txt('cls_overview_count'), count($rows))) . '</h3>'
            . Sheet::table($columns, $rows, null, $this->txt('grid_name'))
            . $membershipHint;
    }

    private function accounts(): AccountLinks
    {
        return new AccountLinks($this->dic->database(), $this->gui->getSchoolObjId());
    }

    /**
     * Compares the students anew with the members of the chosen groups/courses;
     * nobody is added there and nothing is confirmed.
     *
     * @return array<int, string> student id => AccountLinks::MEMBER | MEMBER_CONFIRM | MEMBER_NOT
     */
    private function memberStates(array $students, array $map): array
    {
        $links = $this->accounts();
        $links->sync($students, $map);
        $all = $links->all();
        $members = array_flip($links->members());
        $states = [];
        foreach ($students as $s) {
            $states[$s->id] = AccountLinks::memberState($all[$s->id] ?? null, $members);
        }
        return $states;
    }

    /** "in der Gruppe" | "im Kurs" */
    private function memberPlace(): string
    {
        return $this->txt('cls_member_in_' . $this->accounts()->sourceType());
    }

    /** Button "Mitgliedschaft prüfen" (user decision 2026-12-27). */
    private function checkMembers(): never
    {
        if ($this->accounts()->sources() !== []) {
            $count = array_count_values($this->memberStates($this->editor()->students(), $this->editor()->map()));
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf(
                $this->txt('cls_member_checked'),
                $count[AccountLinks::MEMBER] ?? 0,
                Html::e($this->memberPlace()),
                $count[AccountLinks::MEMBER_CONFIRM] ?? 0,
                $count[AccountLinks::MEMBER_NOT] ?? 0
            ), true);
        }
        $this->redirect('show');
    }

    /**
     * Column "Gruppenmitglied" / "Kursmitglied" (user decision 2026-12-27): is the
     * student in the ILIAS group or course chosen under "ILIAS-Konten"? Found but
     * not confirmed yet: "bitte bestätigen".
     *
     * @return array{0: array<int, string>, 1: string} student id => HTML of the cell, HTML below the table
     */
    private function membership(array $students, array $map): array
    {
        $toAccounts = AccountsTab::mayConfirm($this->gui->getSchoolObjId(), $this->gui->getSchoolRefId(), (int) $this->dic->user()->getId())
            ? $this->ctrl->getLinkTarget($this->gui, 'accounts_show')
            : null;
        $link = fn(string $label): string => $toAccounts === null
            ? $this->e($label)
            : '<a href="' . $this->e($toAccounts) . '">' . $this->e($label) . '</a>';
        if ($this->accounts()->sources() === []) {
            // no group chosen: nobody can be found, an x would be wrong
            return [
                array_fill_keys(array_map(static fn($s): int => $s->id, $students), '–'),
                '<p class="text-muted">' . $this->e($this->txt('cls_member_no_source'))
                    . ($toAccounts !== null ? ' ' . $link($this->txt('acc_choose_source')) : '') . '</p>',
            ];
        }
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('cls_member_check'), $this->link('checkMembers')));
        $place = $this->memberPlace();
        $not = sprintf($this->txt('cls_member_no'), $place);
        $icon = fn(string $image, string $label): string => $this->render(
            $this->ui->symbol()->icon()->custom(\ilUtil::getImagePath('standard/' . $image), $label, 'small')
        );
        $signs = [
            AccountLinks::MEMBER => $icon('icon_ok.svg', $place),
            AccountLinks::MEMBER_CONFIRM => $link($this->txt('cls_member_confirm')),
            AccountLinks::MEMBER_NOT => $icon('icon_not_ok.svg', $not),
        ];
        $states = $this->memberStates($students, $map);
        $legend = [$signs[AccountLinks::MEMBER] . ' ' . $this->e($place), $signs[AccountLinks::MEMBER_NOT] . ' ' . $this->e($not)];
        if (in_array(AccountLinks::MEMBER_CONFIRM, $states, true)) {
            $legend[] = $this->e($this->txt('cls_member_confirm') . ': ' . sprintf($this->txt('cls_member_confirm_info'), $place));
        }
        return [
            array_map(static fn(string $state): string => $signs[$state], $states),
            '<p class="text-muted">' . implode(' &nbsp; ', $legend) . '</p>',
        ];
    }

    // ---------------------------------------------------------------------
    // Upload: format chosen or detected, check first, then "Übernehmen"
    // ---------------------------------------------------------------------

    /**
     * The format of the object's education programme ("Bildungsgang",
     * Settings); null: none set, the format is chosen or detected.
     *
     * @return array{profile: \SchoolAdministration\Modules\Absent\Data\ExportProfile, track: string}|null
     */
    private function trackFormat(): ?array
    {
        $trackId = \ilObjSchoolAdministration::lookupSchoolFormId($this->gui->getSchoolObjId());
        if ($trackId === 0) {
            return null;
        }
        $forms = new \SchoolAdministration\Modules\Absent\Data\SchoolFormRepository($this->dic->database());
        $profile = (new ExportProfileRepository($this->dic->database()))->get($forms->profileId($trackId));
        return $profile !== null ? ['profile' => $profile, 'track' => (string) $forms->title($trackId)] : null;
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = $this->listUploadForm(
            $this->txt('cls_upload'),
            sprintf($this->txt('cls_upload_form_info'), Html::e($this->classTitle()), \SchoolAdministration\School\SisSettings::title($this->plugin, (new \SchoolAdministration\School\SisSettings())->program())),
            'class_list',
            'import'
        );
        $track = $this->trackFormat();
        if ($track !== null) {
            $fixed = new \ilNonEditableValueGUI($this->txt('cls_format'), 'format_view');
            $fixed->setValue(sprintf($this->txt('cls_format_of_track'), $track['profile']->title, $track['track']));
            $fixed->setInfo($this->txt('cls_format_track_info'));
            $form->addItem($fixed);
            return $form;
        }
        $options = ['0' => $this->txt('cls_format_auto')];
        foreach ((new ExportProfileRepository($this->dic->database()))->all() as $profile) {
            $options[(string) $profile->id] = Html::e($profile->title);
        }
        $format = new \ilSelectInputGUI($this->txt('cls_format'), 'format');
        $format->setOptions($options);
        $format->setInfo($this->txt('cls_format_info'));
        $form->addItem($format);
        return $form;
    }

    private function uploadPage(?\ilPropertyFormGUI $form = null): string
    {
        return Intro::html($this->plugin, 'cls_upload_info')
            . ($form ?? $this->uploadForm())->getHTML()
            . $this->listPrompt('xsa_class_prompt', 'class_list_prompt', $this->txt('cls_prompt'), $this->txt('cls_prompt_info'));
    }

    private function import(): string
    {
        $title = $this->classTitle();
        if ($title === '') {
            $this->redirect('show');
        }
        $form = $this->uploadForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->uploadPage($form);
        }
        $table = $this->uploadedTable($form);
        $profiles = new ExportProfileRepository($this->dic->database());
        $track = $this->trackFormat();
        $chosen = $track !== null ? $track['profile']->id : (int) $form->getInput('format');
        $profile = $table === null ? null
            : ($chosen > 0 ? $profiles->get($chosen) : ClassListImport::detect($table->header, $profiles->all()));
        $columns = $table === null ? [] : ClassListImport::columnsFor($table->header, $profile);
        if ($table === null || !ClassListImport::usable($columns)) {
            $form->setValuesByPost();
            $this->failure($this->txt('cls_file_invalid'));
            return $this->uploadPage($form);
        }
        // a list is always taken as a whole and merged into the group (user decision 2026-12-17)
        $parsed = ClassListImport::parse($table, '', $columns);
        if ($parsed['rows'] === []) {
            $form->setValuesByPost();
            $this->failure(sprintf($this->txt('cls_file_empty'), Html::e((string) $title)));
            return $this->uploadPage($form);
        }
        $parsed['profile_id'] = $profile?->id ?? 0;
        $parsed['profile'] = $profile?->title ?? '';
        $this->dropPending();
        $path = \ilFileUtils::ilTempnam();
        file_put_contents($path, json_encode($parsed, JSON_UNESCAPED_UNICODE));
        \ilSession::set(self::PENDING, ['path' => $path, 'obj' => $this->gui->getSchoolObjId()]);
        return $this->preview($parsed);
    }

    /** @param array{rows: array<string, array<string, string>>, skipped: list<int>, other: int, profile: string} $parsed */
    private function preview(array $parsed): string
    {
        $repo = $this->repo();
        $class = $repo->ownClass();
        $keys = $class !== null ? $repo->keys($class['id']) : ['known' => [], 'archived' => []];
        $plan = ClassListImport::plan($keys['known'], $keys['archived'], array_map('strval', array_keys($parsed['rows'])));
        $lines = [sprintf($this->txt('cls_preview_line'), $plan['new'], $plan['updated'], $plan['missing'])];
        $lines[] = $parsed['profile'] !== '' ? sprintf($this->txt('cls_preview_format'), $parsed['profile']) : $this->txt('cls_preview_usual');
        // noticed now, not only when a letter needs the age
        $header = array_keys((array) reset($parsed['rows']));
        $profile = (new ExportProfileRepository($this->dic->database()))->get((int) ($parsed['profile_id'] ?? 0));
        if (!isset(ClassListImport::columnsFor($header, $profile)[ClassListImport::BIRTH_DATE])) {
            $lines[] = $this->txt('cls_preview_no_birth');
        }
        if (($parsed['classes'] ?? []) !== []) {
            $lines[] = sprintf($this->txt('cls_preview_classes'), implode(', ', array_map(
                static fn(string $c, int $n): string => $c . ': ' . $n,
                array_map('strval', array_keys($parsed['classes'])),
                array_values($parsed['classes'])
            )));
        }
        $changes = $this->conflicts($parsed);
        if ($changes['confirmed'] !== []) {
            $lines[] = sprintf($this->txt('cls_preview_taken_over'), count($changes['confirmed']));
        }
        if ($changes['conflicts'] !== []) {
            // "Welcher Wert soll gelten?" (user decision 2026-12-17)
            $html = $this->info($this->e($this->txt('cls_preview') . ' ' . implode(' ', $lines))) . $this->conflictForm($changes['conflicts'])->getHTML();
        } else {
            $confirm = new \ilConfirmationGUI();
            $confirm->setFormAction($this->formAction('apply'));
            $confirm->setHeaderText($this->txt('cls_preview'));
            foreach ($lines as $i => $line) {
                $confirm->addItem('l' . $i, '1', $this->e($line));
            }
            $confirm->setConfirm($this->txt('cls_apply'), $this->cmd('apply'));
            $confirm->setCancel($this->lng('cancel'), $this->cmd('cancel'));
            $html = $confirm->getHTML();
        }
        if ($parsed['skipped'] !== []) {
            $html = $this->info($this->e(sprintf($this->txt('cfg_list_lines_skipped'), implode(', ', $parsed['skipped'])))) . $html;
        }
        return $html;
    }

    /** @return array{rows: array<string, array<string, string>>, skipped: list<int>, other: int, profile_id: int}|null */
    private function pending(): ?array
    {
        $pending = \ilSession::get(self::PENDING);
        if (!is_array($pending) || (int) ($pending['obj'] ?? 0) !== $this->gui->getSchoolObjId()) {
            return null;
        }
        $path = (string) ($pending['path'] ?? '');
        if ($path === '' || !is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) && is_array($data['rows'] ?? null) ? $data : null;
    }

    /** The checked upload is never kept longer than needed. */
    private function dropPending(): void
    {
        $pending = \ilSession::get(self::PENDING);
        if (is_array($pending) && is_string($pending['path'] ?? null) && is_file($pending['path'])) {
            @unlink($pending['path']);
        }
        \ilSession::clear(self::PENDING);
    }

    private function apply(): string
    {
        if ($this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('show');
        }
        $parsed = $this->pending();
        $this->dropPending();
        $title = $this->classTitle();
        if ($parsed === null || $title === '') {
            $this->failure($this->txt('cls_pending_gone'), true);
            $this->redirect('upload');
        }
        $changes = $this->conflicts($parsed);
        $choices = [];
        if ($changes['conflicts'] !== []) {
            $form = $this->conflictForm($changes['conflicts']);
            $form->checkInput();
            foreach (array_keys($changes['conflicts']) as $i) {
                $choices[$i] = (string) $form->getInput('k' . $i);
            }
        }
        $parsed['rows'] = $this->resolve($parsed['rows'], $changes, $choices);
        $this->repo()->apply($title, $parsed['rows'], (int) ($parsed['profile_id'] ?? 0));
        // the accounts of new students are checked at once (user decision 2026-12-17)
        $objId = $this->gui->getSchoolObjId();
        if (AccountsTab::mayConfirm($objId, $this->gui->getSchoolRefId(), (int) $this->dic->user()->getId())) {
            $links = new AccountLinks($this->dic->database(), $objId);
            $editor = new \SchoolAdministration\School\RecordEditor($this->dic->database(), $objId, (int) $this->dic->user()->getId());
            if ($links->sources() === [] || $links->sync($editor->students(), $editor->map()) > 0) {
                $this->success('cls_applied_accounts');
                $this->ctrl->redirect($this->gui, 'accounts_show');
            }
        }
        $this->success('cls_applied');
        $this->redirect('show');
    }

    private function cancel(): string
    {
        $this->dropPending();
        $this->redirect('show');
    }

    /**
     * Open changes by hand against the file (user decision 2026-12-17).
     *
     * @return array{confirmed: list<array{student: int, item: string}>, conflicts: list<array{student: int, key: string, item: string, column: string, old: string, file: string, hand: string}>}
     */
    private function conflicts(array $parsed): array
    {
        $class = $this->repo()->ownClass();
        $open = $this->editor()->log()->open();
        if ($class === null || $open === [] || $parsed['rows'] === []) {
            return ['confirmed' => [], 'conflicts' => []];
        }
        $known = [];
        foreach ($this->repo()->students($class['id']) as $s) {
            $known[$s['key']] = $s['id'];
        }
        $header = array_keys((array) reset($parsed['rows']));
        $profile = (new ExportProfileRepository($this->dic->database()))->get((int) ($parsed['profile_id'] ?? 0));
        $map = $profile !== null ? $profile->mapFor($header) : ImportProfile::map($header);
        return \SchoolAdministration\School\ChangeConflicts::find($parsed['rows'], $known, $open, $map);
    }

    /** "Welcher Wert soll gelten?" per field with an open change and another value in the file. */
    private function conflictForm(array $conflicts): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('apply'));
        $form->setTitle($this->txt('cls_conflicts'));
        $form->setDescription($this->txt('cls_conflicts_info'));
        $empty = $this->txt('off_empty');
        foreach ($conflicts as $i => $c) {
            $student = $this->editor()->student($c['student']);
            $name = $student !== null ? trim($student->lastName() . ', ' . $student->firstName(), ', ') : '';
            $radio = new \ilRadioGroupInputGUI(Html::e($name . ': ' . $this->itemLabel($c['item'])), 'k' . $i);
            $radio->addOption(new \ilRadioOption(sprintf($this->txt('cls_conflict_hand'), $c['hand'] !== '' ? Html::e($c['hand']) : $empty), 'hand'));
            $radio->addOption(new \ilRadioOption(sprintf($this->txt('cls_conflict_file'), $c['file'] !== '' ? Html::e($c['file']) : $empty), 'file'));
            $radio->setValue('hand');
            $form->addItem($radio);
        }
        $form->addCommandButton($this->cmd('apply'), $this->txt('cls_apply'));
        $form->addCommandButton($this->cmd('cancel'), $this->lng('cancel'));
        return $form;
    }

    /**
     * Applies the choices to the rows of the file and closes or renews the open changes.
     *
     * @param array<int, string> $choices index of the conflict => "hand" | "file"
     */
    private function resolve(array $rows, array $changes, array $choices): array
    {
        $log = $this->editor()->log();
        $user = (int) $this->dic->user()->getId();
        foreach ($changes['confirmed'] as $c) {
            $log->markDone($c['student'], \SchoolAdministration\School\ChangeLog::DONE_LIST, $user, $c['item']);
        }
        foreach ($changes['conflicts'] as $i => $c) {
            if (($choices[$i] ?? 'hand') === 'file') {
                $log->markDone($c['student'], \SchoolAdministration\School\ChangeLog::DONE_FILE, $user, $c['item']);
                continue;
            }
            $rows[$c['key']][$c['column']] = $c['hand'];
            if ($c['file'] !== $c['old']) {
                // the school computer has another value now: the change starts from it
                $log->markDone($c['student'], \SchoolAdministration\School\ChangeLog::DONE_REPLACED, $user, $c['item']);
                $log->record($c['student'], $c['item'], $c['file'], $c['hand'], $user);
            }
        }
        return $rows;
    }

    /** Id of the student of the request (row action or single view), 0 if none. */
    // ---------------------------------------------------------------------
    // Report: everything the modules know about one student
    // ---------------------------------------------------------------------

    /** @return array{0: \SchoolAdministration\Modules\Absent\Data\Student, 1: StudentReport} */
    private function requireReport(): array
    {
        $userId = (int) $this->dic->user()->getId();
        $student = $this->editor()->student($this->requestedId());
        if ($student === null || !$this->gui instanceof \ilSchoolAdministrationManageGUI || !StudentReport::mayRead($this->gui->getSchoolObjId(), $userId)) {
            $this->redirect('show');
        }
        return [$student, new StudentReport($this->dic->database(), $this->plugin, $this->dic->resourceStorage(), $this->gui->getSchoolObjId(), $userId)];
    }

    private function reportPage(): string
    {
        [$student, $report] = $this->requireReport();
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $this->navigation($this->order(), (string) $student->id, 'report', self::PARAM_STUDENT);
        $this->dic->toolbar()->addSeparator();
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('rep_data'), $this->viewLink('edit', self::PARAM_STUDENT, (string) $student->id)));
        $html = '<h3>' . $this->e(trim($student->firstName() . ' ' . $student->lastName())) . '</h3>'
            . Intro::html($this->plugin, 'rep_info')
            . '<p>' . $this->render($this->ui->button()->primary($this->txt('rep_pdf'), $this->viewLink('reportPdf', self::PARAM_STUDENT, (string) $student->id))) . '</p>';
        foreach ($report->sections($student) as $section) {
            $rows = '';
            foreach ($section['rows'] as [$label, $text]) {
                $rows .= '<tr><th scope="row" style="width:32%;font-weight:600">' . $this->e($label) . '</th><td>' . nl2br($this->e($text)) . '</td></tr>';
            }
            $html .= $this->render($this->ui->panel()->standard($this->e($section['title']), $this->ui->legacy('<table class="table">' . $rows . '</table>')));
        }
        return $html;
    }

    private function reportPdf(): never
    {
        [$student, $report] = $this->requireReport();
        $name = trim($student->firstName() . ' ' . $student->lastName());
        $asOf = sprintf($this->txt('cb_backup_as_of'), date('d.m.Y H:i'));
        $pdf = new PdfTable($this->txt('rep_title') . ' ' . $name . ' · ' . $asOf, $this->txt('cb_backup_page'), 'P');
        $pdf->heading($this->txt('rep_title') . ' ' . $name, 16);
        $pdf->paragraph($asOf);
        foreach ($report->sections($student) as $section) {
            $pdf->heading($section['title']);
            $pdf->table([60, 126], [], array_map(static fn(array $r): array => [['text' => $r[0], 'bold' => true], $r[1]], $section['rows']), 9.0);
        }
        \ilUtil::deliverData($pdf->bytes(), $this->txt('rep_title') . ' ' . str_replace(['/', '\\', '"'], '-', $name) . ' ' . date('Y-m-d') . '.pdf', 'application/pdf');
        exit;
    }

    private function requestedId(): int
    {
        $id = ListTable::getRequestedId(self::NS_STUDENT);
        return $id > 0 ? $id : $this->queryInt(self::PARAM_STUDENT);
    }

    /** @return list<string> ids of the active students in the order of the list */
    private function order(): array
    {
        $ids = array_map(static fn($s): string => (string) $s->id, $this->editor()->students());
        return self::viewOrder($ids, ListTable::lastOrder('xsa_class_students'));
    }

    /** @return list<string> items of the single view that can be changed */
    private function studentItems(\SchoolAdministration\Modules\Absent\Data\Student $student): array
    {
        return array_merge(\SchoolAdministration\School\Record::STUDENT, \SchoolAdministration\School\Record::otherColumns($student->row, $this->editor()->map()));
    }

    private function studentForm(\SchoolAdministration\Modules\Absent\Data\Student $student, bool $hasNext): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM_STUDENT, $student->id);
        $form->setFormAction($this->formAction('save'));
        $form->setTitle(Html::e(trim($student->lastName() . ', ' . $student->firstName(), ', ')));
        $form->setDescription($this->txt('cls_edit_info'));
        $this->addItems($form, $student, array_fill_keys(\SchoolAdministration\School\Record::READ_ONLY, null), true);
        $this->addItems($form, $student, array_fill_keys(\SchoolAdministration\School\Record::STUDENT, null));
        $others = \SchoolAdministration\School\Record::otherColumns($student->row, $this->editor()->map());
        if ($others !== []) {
            $this->addSection($form, $this->txt('cls_edit_other'), $this->txt('cls_edit_other_info'));
            $this->addItems($form, $student, array_fill_keys($others, null));
        }
        $this->addSaveButtons($form, $hasNext);
        return $form;
    }

    private function editPage(?\ilPropertyFormGUI $form = null): string
    {
        $this->keepGaps();
        $student = $this->editor()->student($this->requestedId());
        if ($student === null || $this->editor()->isArchived($student->id)) {
            $this->redirect('show');
        }
        $order = $this->order();
        $this->navigation($order, (string) $student->id, 'edit', self::PARAM_STUDENT);
        $this->ctrl->setParameter($this->gui, self::PARAM_STUDENT, $student->id);
        // inside a module (Sprechtag › Lücken finden) a student is only corrected
        if ($this->gui instanceof \ilSchoolAdministrationManageGUI) {
            $this->dic->toolbar()->addSeparator();
            $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('cls_archive'), $this->link('archive')));
            if (StudentReport::mayRead($this->gui->getSchoolObjId(), (int) $this->dic->user()->getId())) {
                $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('rep_title'), $this->link('report')));
            }
            $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('ltr_filed'), LetterTab::filedLink($this->gui, $student->id, 'classes_edit')));
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_STUDENT, null);
        return ($form ?? $this->studentForm($student, self::nextId($order, (string) $student->id) !== null))->getHTML();
    }

    private function saveStudent(string $action): string
    {
        $this->keepGaps();
        $student = $this->editor()->student($this->requestedId());
        if ($student === null || $this->editor()->isArchived($student->id)) {
            $this->redirect('show');
        }
        $order = $this->order();
        $next = self::nextId($order, (string) $student->id);
        $form = $this->studentForm($student, $next !== null);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->editPage($form);
        }
        $this->savedMessage($this->editor()->save($student, self::readItems($form, $this->studentItems($student))));
        $this->afterSave($action, self::PARAM_STUDENT, (string) $student->id, $next);
    }

    /** E-mail to all or the chosen active students (Bcc, ILIAS mail editor). */
    private function mail(bool $all): never
    {
        $students = [];
        foreach ((new \SchoolAdministration\School\ClassData($this->dic->database(), $this->gui->getSchoolObjId()))->students() as $s) {
            $students[(string) $s->id] = $s;
        }
        $ids = $all ? array_keys($students) : MailLink::chosen(self::NS_STUDENT, array_keys($students));
        $bcc = [];
        $missing = [];
        foreach ($ids as $id) {
            $mails = \SchoolAdministration\School\Contacts::emails([$students[$id]->get('email')]);
            if ($mails === []) {
                $missing[] = trim($students[$id]->firstName() . ' ' . $students[$id]->lastName());
            }
            $bcc = array_merge($bcc, $mails);
        }
        MailLink::open($this->gui, $this->cmd('show'), [], \SchoolAdministration\School\Contacts::emails($bcc), $missing, $this->plugin);
    }

    private function archive(bool $archived): string
    {
        $class = $this->repo()->ownClass();
        if ($class === null) {
            $this->redirect('show');
        }
        $ids = array_map('intval', ListTable::getRequestedIds(self::NS_STUDENT));
        if ($ids === [] && $this->queryInt(self::PARAM_STUDENT) > 0) {
            $ids = [$this->queryInt(self::PARAM_STUDENT)];
        }
        $this->repo()->setArchived($class['id'], $ids, $archived);
        $this->success($archived ? 'cls_archived' : 'cls_restored');
        if ($archived) {
            // back to the sheet "Daten", where students are marked as left
            $this->ctrl->redirect($this->gui, 'grid_show');
        }
        $this->redirect('archived');
    }
}
