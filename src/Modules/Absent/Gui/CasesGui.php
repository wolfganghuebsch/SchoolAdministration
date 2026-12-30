<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\PdfConverter;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\Stage;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\Absent\Procedure\AbsenceDays;
use SchoolAdministration\Modules\Absent\Procedure\ClassBookDays;
use SchoolAdministration\Modules\Absent\Procedure\AttachmentRepository;
use SchoolAdministration\Modules\Absent\Procedure\CaseSummary;
use SchoolAdministration\Modules\Absent\Procedure\FieldInfo;
use SchoolAdministration\Modules\Absent\Procedure\LetterDocument;
use SchoolAdministration\Modules\Absent\Procedure\LetterOffers;
use SchoolAdministration\Modules\Absent\Procedure\LetterValues;
use SchoolAdministration\Modules\Absent\Procedure\Procedure;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureLetter;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Briefe" (start page of a class): "Brief schreiben für …" (WriteGui),
 * the running absence procedures, the procedure page with its letters, and the letter
 * assistant: step, letter date, days of absence, salutation → check page
 * with every merge field (correctable) → Word/PDF → "mark as sent".
 * Problems are notes, never blocking.
 */
final class CasesGui extends AbsentPage
{
    public const COMMANDS = [
        'absCases', 'absCase', 'absCaseClose', 'absCaseCloseDo', 'absCasePause', 'absCasePauseDo', 'absCaseResume',
        'absResubmit', 'absResubmitSave', 'absResubmitDone',
        'absLetterNew', 'absLetterCreate', 'absLetterEdit', 'absLetterUpdate', 'absLetter', 'absLetterSave',
        'absLetterDocx', 'absLetterPdf', 'absLetterSent', 'absLetterSentSave', 'absLetterDelete', 'absLetterDeleteDo',
        'absCaseFor', 'absNext', 'absNextGo', 'absStepNew', 'absStepCreate', 'absStep', 'absStepEdit', 'absStepUpdate',
        'absStepDelete', 'absStepDeleteDo', 'absCaseSummary',
        'absLetterNote', 'absLetterNoteSave',
        'absLetterCancel', 'absLetterCancelDo', 'absAttachGet', 'absAttachDelete', 'absAttachDeleteDo',
        'absSetAdult', 'absInitialsSave', 'absLetterInputs',
    ];
    private const P_ADULT = 'xsa_adult';
    /** A step of the school form chosen for the next entry; "other" = a step nobody planned. */
    public const P_STAGE = 'xsa_stage';
    private const OTHER = 'other';
    /** P_STAGE value for a short dated note (no step of the school form). */
    private const NOTE = 'note';
    /** P_STAGE value for a talk nobody planned (always offered under "Anderen Schritt wählen"). */
    private const TALK = 'talk';
    public const P_CASE = 'xsa_case';
    public const P_LETTER = 'xsa_letter';
    private const P_ATTACHMENT = 'xsa_att';
    private const NS_CASES = 'xsa_abscase';
    private const NS_LETTERS = 'xsa_absletter';

    private ProcedureRepository $procedures;
    private StageRepository $stages;
    private AttachmentRepository $attachments;
    private ?bool $vocational = null;

    public function __construct(\ilSchoolAdministrationEntryGUI $gui, \ilPlugin $plugin)
    {
        parent::__construct($gui, $plugin);
        $this->procedures = new ProcedureRepository($this->dic->database());
        $this->stages = new StageRepository($this->dic->database());
        $this->attachments = new AttachmentRepository($this->dic->database(), $this->dic->resourceStorage());
    }

    /** Commands that change a procedure: never on a closed one (it is read-only). */
    private const CHANGES = [
        'absNext', 'absNextGo', 'absStepNew', 'absStepCreate', 'absStepEdit', 'absStepUpdate', 'absStepDelete', 'absStepDeleteDo',
        'absLetterNote', 'absLetterNoteSave', 'absLetterCancel', 'absLetterCancelDo', 'absAttachDelete', 'absAttachDeleteDo',
        'absCaseClose', 'absCaseCloseDo', 'absCasePause', 'absCasePauseDo', 'absCaseResume',
        'absLetterNew', 'absLetterCreate', 'absLetterEdit', 'absLetterUpdate', 'absLetterSave', 'absLetterInputs',
        'absLetterSent', 'absLetterSentSave', 'absLetterDelete', 'absLetterDeleteDo',
    ];

    public function execute(string $command): string
    {
        if (in_array($command, self::CHANGES, true)) {
            $this->requireNotClosed();
        }
        return match ($command) {
            'absCaseFor' => $this->caseFor(),
            'absNext' => $this->nextForm($this->requireCase()),
            'absNextGo' => $this->nextGo($this->requireCase()),
            'absStepNew' => $this->stepPage($this->requireCase(), null),
            'absStepCreate' => $this->saveStep($this->requireCase(), null),
            'absStep' => $this->showStep(...$this->requireStep()),
            'absStepEdit' => $this->stepPage(...$this->requireStep()),
            'absStepUpdate' => $this->saveStep(...$this->requireStep()),
            'absStepDelete' => $this->confirmDeleteStep(...$this->requireStep()),
            'absStepDeleteDo' => $this->deleteStep(...$this->requireStep()),
            'absCase' => $this->showCase($this->requireCase()),
            'absSetAdult' => $this->setAdult($this->requireRunning()),
            'absCaseSummary' => $this->summary($this->requireCase()),
            'absLetterNote' => $this->letterNotePage(...$this->requireLetterKind()),
            'absLetterNoteSave' => $this->saveLetterNote(...$this->requireLetterKind()),
            'absLetterCancel' => $this->confirmCancel(...$this->requireSent()),
            'absLetterCancelDo' => $this->cancel(...$this->requireSent()),
            'absAttachGet' => $this->deliverAttachment(...$this->requireAttachment()),
            'absAttachDelete' => $this->confirmDeleteAttachment(...$this->requireAttachment()),
            'absAttachDeleteDo' => $this->deleteAttachment(...$this->requireAttachment()),
            'absCaseClose' => $this->confirmClose($this->requireCase()),
            'absCaseCloseDo' => $this->close($this->requireCase()),
            'absCasePause' => $this->pausePage($this->requireCase()),
            'absCasePauseDo' => $this->pause($this->requireCase()),
            'absCaseResume' => $this->resume($this->requireCase()),
            'absResubmit' => $this->resubmitPage($this->requireRunning()),
            'absResubmitSave' => $this->saveResubmit($this->requireRunning()),
            'absResubmitDone' => $this->resubmitDone($this->requireRunning()),
            'absLetterNew' => $this->letterForm($this->requireLetterCase(), null),
            'absLetterCreate' => $this->saveLetterForm($this->requireLetterCase(), null),
            'absLetterEdit' => $this->letterForm(...$this->requireDraft()),
            'absLetterUpdate' => $this->saveLetterForm(...$this->requireDraft()),
            'absLetter' => $this->check(...$this->requireLetterKind()),
            'absLetterSave' => $this->saveCorrections(...$this->requireDraft()),
            'absInitialsSave' => $this->saveInitials(...$this->requireDraft()),
            'absLetterInputs' => $this->saveInputs(...$this->requireDraft()),
            'absLetterDocx' => $this->download(false, ...$this->requireLetter()),
            'absLetterPdf' => $this->download(true, ...$this->requireLetter()),
            'absLetterSent' => $this->sentForm(...$this->requireDraft()),
            'absLetterSentSave' => $this->saveSent(...$this->requireDraft()),
            'absLetterDelete' => $this->confirmDelete(...$this->requireDraft()),
            'absLetterDeleteDo' => $this->delete(...$this->requireDraft()),
            default => $this->overview(),
        };
    }

    // ---------------------------------------------------------------------
    // Start page
    // ---------------------------------------------------------------------

    private function overview(): string
    {
        $class = $this->schoolClass();
        $count = $this->students->count($this->entryId);
        if ($class->formId === 0 && \SchoolAdministration\School\Gui\TrackChoice::missing($this->objId())) {
            // the Bildungsgang is chosen once for the class, on its first page
            return $this->intro('abs_cases_info') . $this->render($this->ui->messageBox()->info($this->txt('track_missing'))->withButtons([
                $this->ui->button()->standard($this->txt('track_choose'), $this->ctrl->getLinkTargetByClass(\ilObjSchoolAdministrationGUI::class, 'showOverview')),
            ]));
        }
        if ($class->formId === 0 || $count === 0) {
            // setting up: two things to do, in one box
            return $this->intro('abs_cases_info') . $this->render($this->ui->messageBox()->info($this->txt('abs_cases_setup'))->withButtons([
                $this->ui->button()->standard($this->txt('abs_cases_setup_class'), $this->ctrl->getLinkTarget($this->gui, 'absClass')),
                $this->ui->button()->standard($this->txt('abs_cases_setup_list'), $this->ctrl->getLinkTarget($this->gui, 'absData')),
            ]));
        }
        // first who the letter is about, then the letters that fit (WriteGui)
        $this->studentToolbar();
        $open = $this->procedures->running($this->entryId);
        $line = implode(' · ', array_filter([
            (new SchoolFormRepository($this->dic->database()))->title($class->formId),
            $class->teacherName !== '' ? sprintf($this->txt('abs_overview_teacher'), $class->teacherName) : null,
            sprintf($this->txt('abs_overview_count'), $count),
        ]));
        $html = $this->intro('abs_cases_info') . '<p>' . $this->e($line) . '</p>';
        $html .= $open === [] ? '' : $this->casesTable($open);
        return $html . '<p>' . $this->e($this->reminderLine()) . '</p>';
    }

    /** "Brief schreiben für …" on top of the start page. */
    private function studentToolbar(): void
    {
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $options = ['' => $this->txt('abs_write_choose')];
        foreach ($this->studentsById() as $id => $s) {
            if ($s->present) {
                $options[(string) $id] = Html::e($s->lastName() . ', ' . $s->firstName());
            }
        }
        $select = new \ilSelectInputGUI($this->txt('abs_write_student'), WriteGui::P_STUDENT);
        $select->setOptions($options);
        $toolbar = $this->dic->toolbar();
        $toolbar->setFormAction($this->ctrl->getFormAction($this->gui, 'absWrite'));
        $toolbar->addInputItem($select, true);
        // the toolbar puts a primary button in front of its fields; it belongs behind this one
        $go = \ilSubmitButton::getInstance();
        $go->setPrimary(true);
        $go->setCaption($this->txt('abs_write_go'), false);
        $go->setCommand('absWrite');
        $toolbar->addText($go->render());
    }

    /**
     * Running procedures as a core item list in two groups: "to do" (a
     * letter not sent yet, or the next step is due) and "running"; each
     * item opens its procedure. Soonest due first.
     *
     * @param list<Procedure> $open
     */
    private function casesTable(array $open): string
    {
        $students = $this->studentsById();
        $today = new \DateTimeImmutable('today');
        $item = $this->ui->item();
        $colors = new \ILIAS\Data\Factory();
        $groups = ['todo' => [], 'running' => [], 'paused' => []];
        foreach ($open as $p) {
            $student = $students[$p->studentId] ?? null;
            $last = $this->lastLetter($p);
            $due = $last !== null ? $this->nextDue($last) : null;
            $paused = $p->status === Procedure::PAUSED;
            // a due follow-up is "to do" also for a resting procedure
            $todo = $p->resubmitDue($today)
                || (!$paused && ($last === null || $last->status === ProcedureLetter::DRAFT || ($due !== null && $due <= $today)));
            $this->ctrl->setParameter($this->gui, self::P_CASE, $p->id);
            $link = $this->ctrl->getLinkTarget($this->gui, 'absCase');
            $this->ctrl->setParameter($this->gui, self::P_CASE, null);
            $name = $student !== null ? $student->lastName() . ', ' . $student->firstName() : '–';
            $properties = [
                // age of today: a birthday changes it without any upload
                $this->txt('abs_age') => $this->ageLabel($student, $today),
                $this->txt('abs_case_state') => $last !== null ? $this->stateLabel($last) : $this->txt('abs_case_no_letter'),
            ];
            if ($due !== null) {
                $properties[$this->txt($this->toCompany() ? 'abs_case_due_further' : 'abs_case_due')] = $due <= $today
                    ? sprintf($this->txt('abs_case_due_since'), $due->format('d.m.Y'))
                    : $due->format('d.m.Y');
            }
            if ($p->resubmitDay() !== null) {
                $properties[$this->txt('abs_resubmit')] = $p->resubmitDay()->format('d.m.Y');
            }
            $entry = $item->standard($this->ui->button()->shy($this->e($name), $link))
                ->withDescription($last !== null ? $this->e($this->stepLabel($last)) : $this->txt('abs_case_no_letter'))
                ->withProperties($properties)
                ->withActions($this->ui->dropdown()->standard([$this->ui->button()->shy($this->txt('abs_open'), $link)]));
            if ($todo) {
                $entry = $entry->withColor($colors->color('#e8a33d'));
            }
            $groups[$todo ? 'todo' : ($paused ? 'paused' : 'running')][] = [$due?->format('Y-m-d') ?? '0000', mb_strtolower($name), $entry];
        }
        $html = [];
        foreach ($groups as $key => $entries) {
            if ($entries === []) {
                continue;
            }
            usort($entries, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $html[] = $item->group(sprintf($this->txt('abs_cases_group_' . $key), count($entries)), array_column($entries, 2));
        }
        return $this->render($this->ui->panel()->listing()->standard($this->txt('abs_overview_cases'), $html));
    }

    /** "Ihre Erinnerungen: an · …" (own settings, else the school's). */
    private function reminderLine(): string
    {
        $own = $this->classes->access($this->entryId)[$this->dic->user()->getId()] ?? null;
        $settings = new AbsentSettings();
        if ($own === null || !$own['reminders'] || !$settings->cronOn()) {
            return $this->txt('abs_overview_reminders_off');
        }
        return sprintf(
            $this->txt('abs_overview_reminders'),
            $own['draft_days'] > 0 ? $own['draft_days'] : $settings->draftDays(),
            $own['next_days'] > 0 ? $own['next_days'] : $settings->nextDays()
        );
    }

    // ---------------------------------------------------------------------
    // Start a procedure
    // ---------------------------------------------------------------------

    /**
     * Opens the running procedure of the student or starts one without a
     * letter (e.g. for a talk or a note). Archived students get none.
     */
    private function caseFor(): string
    {
        $studentId = $this->queryInt(WriteGui::P_STUDENT) ?: ListTable::getRequestedId(StudentListGui::NS);
        $student = $this->studentsById()[$studentId] ?? null;
        if ($student === null || !$student->present) {
            $this->redirect('absCases');
        }
        $case = $this->procedures->openFor($this->entryId, $studentId);
        if ($case === null) {
            $case = $this->procedures->create($this->entryId, $studentId, $this->dic->user()->getId());
            $this->classes->touch($this->entryId);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    // ---------------------------------------------------------------------
    // Procedure page
    // ---------------------------------------------------------------------

    private function showCase(Procedure $case): string
    {
        $student = $this->student($case);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        // one clear next step (letter: "<title> schreiben"); rare actions in "Weitere Aktionen"
        $next = null;
        $primary = null;
        $more = [];
        if ($case->status === Procedure::OPEN) {
            $next = $student !== null ? $this->stages->get($this->suggestStage($case, $this->schoolClass()->formId, $student->isMinorOn(new \DateTimeImmutable('today')) ?? true)) : null;
            if ($next !== null) {
                $this->ctrl->setParameter($this->gui, self::P_STAGE, $next->id);
                // vocational school: no steps; after a letter to the company the next one is a further letter
                $further = $this->toCompany() && $next->isLetter() && array_filter(
                    $this->procedures->letters($case),
                    static fn(ProcedureLetter $l): bool => $l->isLetter() && $l->status === ProcedureLetter::SENT
                ) !== [];
                $primary = $this->ui->button()->primary(
                    $further ? $this->txt('abs_case_write_further')
                        : sprintf($this->txt($next->isLetter() ? 'abs_case_write_letter' : 'abs_case_next_step'), $this->e($next->title)),
                    $this->ctrl->getLinkTarget($this->gui, $next->isLetter() ? 'absLetterNew' : 'absStepNew')
                );
                $this->ctrl->setParameter($this->gui, self::P_STAGE, null);
            }
            $more[] = $this->ui->button()->shy($this->txt($this->toCompany() ? 'abs_case_other_entry' : 'abs_case_other_step'), $this->ctrl->getLinkTarget($this->gui, 'absNext'));
        } elseif ($case->status === Procedure::PAUSED) {
            $primary = $this->ui->button()->primary($this->txt('abs_case_resume'), $this->ctrl->getLinkTarget($this->gui, 'absCaseResume'));
        }
        $letters = $this->procedures->letters($case);
        if ($primary !== null && $letters !== []) {
            // with no entry yet the button stands in the empty box instead
            $this->dic->toolbar()->addComponent($primary);
        }
        if ($case->isRunning()) {
            $this->ctrl->setParameter($this->gui, self::P_STAGE, self::NOTE);
            $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('abs_case_add_note'), $this->ctrl->getLinkTarget($this->gui, 'absStepNew')));
            $this->ctrl->setParameter($this->gui, self::P_STAGE, null);
            if ($case->resubmitDay() === null) {
                $more[] = $this->ui->button()->shy($this->txt('abs_resubmit_add'), $this->ctrl->getLinkTarget($this->gui, 'absResubmit'));
            }
        }
        $more[] = $this->ui->button()->shy($this->txt('abs_case_summary'), $this->ctrl->getLinkTarget($this->gui, 'absCaseSummary'));
        if ($case->status === Procedure::OPEN) {
            $more[] = $this->ui->button()->shy($this->txt('abs_case_pause'), $this->ctrl->getLinkTarget($this->gui, 'absCasePause'));
        }
        if ($case->isRunning()) {
            $more[] = $this->ui->button()->shy($this->txt('abs_case_close'), $this->ctrl->getLinkTarget($this->gui, 'absCaseClose'));
        }
        $this->dic->toolbar()->addComponent($this->ui->dropdown()->standard($more)->withLabel($this->txt('abs_case_more')));
        $minor = $student?->isMinorOn(new \DateTimeImmutable('today'));
        $line = implode(' · ', array_filter([
            $student !== null ? $student->firstName() . ' ' . $student->lastName() : null,
            $student?->birthDate()?->format('d.m.Y'),
            $minor === null ? null : $this->txt($minor ? 'abs_minor' : 'abs_adult'),
            $this->statusLabel($case),
        ]));
        $html = '<h3>' . $this->e($line) . '</h3>';
        if ($student !== null && $student->birthDate() === null && $case->isRunning()) {
            // no birth date in the class master data: the teacher says whether minor or adult
            $buttons = [];
            foreach ([1 => 'abs_age_btn_adult', 0 => 'abs_age_btn_minor'] as $value => $key) {
                $this->ctrl->setParameter($this->gui, self::P_ADULT, $value);
                $buttons[] = $this->ui->button()->standard($this->txt($key), $this->ctrl->getLinkTarget($this->gui, 'absSetAdult'));
            }
            $this->ctrl->setParameter($this->gui, self::P_ADULT, null);
            $text = $minor === null
                ? sprintf($this->txt('abs_age_choose'), $student->firstName() . ' ' . $student->lastName())
                : sprintf($this->txt('abs_age_chosen'), $this->txt($minor ? 'abs_minor' : 'abs_adult'));
            $html .= $this->render($this->ui->messageBox()->info($this->e($text))->withButtons($buttons));
        }
        if ($case->isRunning() && $case->resubmitDay() !== null) {
            // the follow-up with "change" and "done" in one box
            $text = sprintf($this->txt('abs_resubmit_on'), $case->resubmitDay()->format('d.m.Y'))
                . ($case->resubmitNote !== '' ? ': ' . $case->resubmitNote : '');
            $html .= $this->render($this->ui->messageBox()->info($this->e($text))->withButtons([
                $this->ui->button()->standard($this->txt('abs_resubmit_done'), $this->ctrl->getLinkTarget($this->gui, 'absResubmitDone')),
                $this->ui->button()->standard($this->dic->language()->txt('edit'), $this->ctrl->getLinkTarget($this->gui, 'absResubmit')),
            ]));
        }
        $missing = $case->status === Procedure::OPEN && $student !== null ? $this->missingBox($next) : '';
        $html .= $missing;
        if ($letters === []) {
            if ($missing === '') {
                $box = $this->ui->messageBox()->info($this->txt('abs_case_no_letter'));
                $html .= $this->render($primary !== null ? $box->withButtons([$primary]) : $box);
            }
        } else {
            $records = [];
            $files = $this->attachments->namesByLetter($case->id);
            foreach (array_reverse($letters) as $l) {
                $records[] = [
                    'id' => (string) $l->id,
                    'data' => [
                        'step' => ListTable::text($this->stepLabel($l)),
                        'date' => ListTable::text($l->when()),
                        'state' => ListTable::text(match (true) {
                            $l->isLetter() => $this->stateLabel($l),
                            $l->isNote() => '–',
                            default => $this->txt('abs_step_done'),
                        }),
                        'details' => ListTable::text($this->details($l, $files[$l->id] ?? [])),
                    ],
                    'sort' => ['date' => $l->sortKey()],
                ];
            }
            $column = $this->ui->table()->column();
            $table = new ListTable('xsa_abs_letters', $this->txt('abs_case_steps'), [
                'step' => $column->text($this->txt('abs_case_step')),
                'date' => $column->text($this->txt('abs_case_date')),
                'state' => $column->text($this->txt('abs_case_state')),
                'details' => $column->text($this->txt('abs_case_details')),
            ], $records, 50);
            $html .= $table->withRowAction('open', $this->txt('abs_open'), $this->ctrl->getLinkTarget($this->gui, 'absLetter'), self::NS_LETTERS)->render();
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $html;
    }

    /**
     * What is missing in the administration before the next letter can be
     * written: the steps of the programme or the Word template of the step.
     * One box with a button to the place for who may change it, else whom to ask.
     */
    private function missingBox(?Stage $next): string
    {
        $formId = $this->schoolClass()->formId;
        $form = (string) (new SchoolFormRepository($this->dic->database()))->title($formId);
        if ($next === null) {
            $text = sprintf($this->txt('abs_case_no_steps'), $form);
            $button = 'abs_case_no_steps_button';
        } elseif ($next->isLetter() && !$this->hasTemplate($next)) {
            $text = sprintf($this->txt('abs_case_no_template'), $next->title);
            $button = 'abs_case_no_template_button';
        } else {
            return '';
        }
        $link = ConfigLink::to('absforms_show');
        if ($link === null) {
            return $this->render($this->ui->messageBox()->info($this->e($text . ' ' . $this->txt('abs_case_missing_ask'))));
        }
        return $this->render($this->ui->messageBox()->info($this->e($text))->withButtons([
            $this->ui->button()->standard($this->txt($button), $link),
        ]));
    }

    private function hasTemplate(Stage $stage): bool
    {
        $template = $stage->templateId > 0 ? (new LetterTemplateRepository($this->dic->database(), AbsentModule::ID))->get($stage->templateId) : null;
        return $template !== null && strtolower(pathinfo((string) $template['file_name'], PATHINFO_EXTENSION)) === 'docx';
    }

    /**
     * Column "Details" of the procedure page: what matters for the kind of
     * entry (days of absence, participants, person, heading of a note) and
     * the names of its attachments.
     *
     * @param list<string> $files
     */
    private function details(ProcedureLetter $l, array $files): string
    {
        $parts = [];
        if ($l->isLetter()) {
            $parts[] = sprintf($this->txt('abs_details_days'), (new AbsenceDays($l->absences, $l->letterDay()))->count());
            if ($l->recipient === LetterValues::COMPANY) {
                $parts[] = $this->txt('abs_details_to_company');
            }
        } elseif ($l->isNote()) {
            $parts[] = $l->stageTitle;
        } elseif ($l->personId > 0) {
            $c = (new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database()))->contact($l->personId);
            $parts[] = $c === null ? '' : $c['full_name'] . ($c['role'] !== '' ? ' (' . $c['role'] . ')' : '');
        } elseif ($l->participants !== '') {
            $parts[] = $l->participants;
        }
        if ($files !== []) {
            $parts[] = sprintf($this->txt('abs_details_files'), implode(', ', $files));
        }
        $text = implode(' · ', array_filter($parts, static fn(string $p): bool => trim($p) !== ''));
        return $text !== '' ? $text : '–';
    }

    /**
     * The whole procedure as plain text with the student's name, to copy
     * (button "In die Zwischenablage kopieren"; if the browser refuses,
     * the text is selected for Ctrl+C).
     */
    private function summary(Procedure $case): string
    {
        $student = $this->student($case);
        $name = $student !== null ? $student->firstName() . ' ' . $student->lastName() : '–';
        $contacts = new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database());
        $steps = [];
        $files = $this->attachments->namesByLetter($case->id);
        foreach ($this->procedures->letters($case) as $l) {
            $details = [];
            if ($l->isLetter()) {
                $details[$this->txt('abs_letter_days_count')] = (string) (new AbsenceDays($l->absences, $l->letterDay()))->count();
            }
            if ($l->personId > 0) {
                $c = $contacts->contact($l->personId);
                $details[$this->txt('abs_step_person')] = $c === null ? '–' : $c['full_name'] . ($c['role'] !== '' ? ' (' . $c['role'] . ')' : '');
            }
            $details[$this->txt('abs_step_participants')] = $l->participants;
            $details[$this->txt('abs_step_note')] = $l->note;
            $details[$this->txt('abs_attachments')] = implode(', ', $files[$l->id] ?? []);
            $steps[] = [
                'date' => $l->sortKey(),
                'label' => $l->isNote() && $l->stageTitle !== '' ? $this->stepLabel($l) . ': ' . $l->stageTitle : $this->stepLabel($l),
                'state' => $l->isNote() ? $l->when() : $this->stateLabel($l),
                'details' => $details,
            ];
        }
        $text = CaseSummary::text(
            sprintf($this->txt('abs_summary_heading'), $name, $this->className($student), date('d.m.Y', $case->created)),
            sprintf($this->txt('abs_summary_state'), $this->statusLabel($case))
                . ($case->resubmitDay() !== null
                    ? ' · ' . sprintf($this->txt('abs_resubmit_on'), $case->resubmitDay()->format('d.m.Y')) . ($case->resubmitNote !== '' ? ': ' . $case->resubmitNote : '')
                    : ''),
            $steps
        );
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $back = $this->ui->button()->standard($this->txt('abs_back_case'), $this->ctrl->getLinkTarget($this->gui, 'absCase'));
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $this->intro('abs_summary_info')
            . \SchoolAdministration\UI\CopyText::html('xsa_case_summary', $text, $this->txt('abs_summary_copy'), $this->txt('abs_summary_copied'), $this->txt('abs_case_summary'))
            . '<p>' . $this->render($back) . '</p>';
    }

    private function statusLabel(Procedure $case): string
    {
        return $this->txt(match ($case->status) {
            Procedure::OPEN => 'abs_case_open',
            Procedure::PAUSED => 'abs_case_paused',
            default => 'abs_case_closed',
        });
    }

    /** "Verfahren ruhen lassen": optional reason, kept as a note of the procedure. */
    private function pauseForm(Procedure $case): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $action = $this->ctrl->getFormAction($this->gui, 'absCasePauseDo');
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'pause' => $field->section([
                'reason' => $field->textarea($this->txt('abs_case_pause_reason'), $this->txt('abs_case_pause_reason_info')),
            ], $this->txt('abs_case_pause'), $this->txt('abs_case_pause_info')),
        ])->withSubmitLabel($this->txt('abs_case_pause'));
    }

    private function pausePage(Procedure $case, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        if ($case->status !== Procedure::OPEN) {
            $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
            $this->redirect('absCase');
        }
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->render($form ?? $this->pauseForm($case));
    }

    private function pause(Procedure $case): string
    {
        $form = $this->pauseForm($case)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data) || $case->status !== Procedure::OPEN) {
            return $this->pausePage($case, $form);
        }
        $case->status = Procedure::PAUSED;
        $this->procedures->save($case);
        $this->statusNote($case, $this->txt('abs_case_paused_note'), trim((string) ($data['pause']['reason'] ?? '')));
        $this->message('success', $this->txt('abs_case_paused_msg'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    private function resume(Procedure $case): string
    {
        if ($case->status === Procedure::PAUSED) {
            $case->status = Procedure::OPEN;
            $this->procedures->save($case);
            $this->statusNote($case, $this->txt('abs_case_resumed_note'), '');
            $this->message('success', $this->txt('abs_case_resumed_msg'), true);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    /** @return Procedure an open or resting procedure (a follow-up only for these) */
    /** Minor or adult set by hand (only when the birth date is missing). */
    private function setAdult(Procedure $case): string
    {
        $student = $this->student($case);
        if ($student !== null && $student->birthDate() === null) {
            $this->students->setAdult($this->entryId, $student->id, $this->queryInt(self::P_ADULT) === 1);
            $this->message('success', $this->txt('abs_age_saved'), true);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    private function requireRunning(): Procedure
    {
        $case = $this->requireCase();
        if (!$case->isRunning()) {
            $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
            $this->redirect('absCase');
        }
        return $case;
    }

    /** "Wiedervorlage": a date to look at the procedure again, with a note; one per procedure. */
    private function resubmitForm(Procedure $case): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $action = $this->ctrl->getFormAction($this->gui, 'absResubmitSave');
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'resubmit' => $field->section([
                'date' => $field->dateTime($this->txt('abs_resubmit_date'), $this->txt('abs_resubmit_date_info'))
                    ->withRequired(true)
                    ->withValue($case->resubmitDay() ?? new \DateTimeImmutable('+7 days')),
                'note' => $field->textarea($this->txt('abs_step_note'), $this->txt('abs_resubmit_note_info'))
                    ->withValue($case->resubmitNote),
            ], $this->txt('abs_resubmit'), $this->txt('abs_resubmit_info')),
        ])->withSubmitLabel($this->dic->language()->txt('save'));
    }

    private function resubmitPage(Procedure $case, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->render($form ?? $this->resubmitForm($case));
    }

    private function saveResubmit(Procedure $case): string
    {
        $form = $this->resubmitForm($case)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->resubmitPage($case, $form);
        }
        $date = $data['resubmit']['date'] instanceof \DateTimeImmutable ? $data['resubmit']['date'] : new \DateTimeImmutable('+7 days');
        $case->resubmitDate = $date->format('Y-m-d');
        $case->resubmitNote = trim((string) ($data['resubmit']['note'] ?? ''));
        $this->procedures->save($case);
        $this->classes->touch($this->entryId);
        $this->message('success', $this->txt('abs_resubmit_saved'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    /** Done: the follow-up goes, a note keeps it in the list of the procedure. */
    private function resubmitDone(Procedure $case): string
    {
        if ($case->resubmitDay() !== null) {
            $title = sprintf($this->txt('abs_resubmit_done_note'), $case->resubmitDay()->format('d.m.Y'));
            $note = $case->resubmitNote;
            $case->resubmitDate = '';
            $case->resubmitNote = '';
            $this->procedures->save($case);
            $this->statusNote($case, $title, $note);
            $this->message('success', $this->txt('abs_resubmit_done_msg'), true);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    /** A note in the list of the procedure when it rests or goes on (so its history stays visible). */
    private function statusNote(Procedure $case, string $title, string $text): void
    {
        $minor = $this->student($case)?->isMinorOn(new \DateTimeImmutable('today')) ?? true;
        $note = new ProcedureLetter(0, $case->id, 0, $minor ? Stage::MINOR : Stage::ADULT, 0, $title, ProcedureLetter::SENT, kind: ProcedureLetter::KIND_NOTE);
        $note->letterDate = date('Y-m-d');
        $note->sentDate = $note->letterDate;
        $note->time = date('H:i');
        $note->note = $text;
        $this->procedures->saveLetter($note, $this->dic->user()->getId());
        $this->classes->touch($this->entryId);
    }

    private function confirmClose(Procedure $case): string
    {
        $student = $this->student($case);
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'absCaseCloseDo'));
        $drafts = array_filter($this->procedures->letters($case), static fn(ProcedureLetter $l): bool => $l->isLetter() && $l->status === ProcedureLetter::DRAFT);
        $confirm->setHeaderText($this->txt('abs_case_close_confirm') . ($drafts !== [] ? ' ' . $this->txt('abs_case_close_drafts') : ''));
        $confirm->addItem('case', (string) $case->id, $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : ''));
        $confirm->setConfirm($this->txt('abs_case_close'), 'absCaseCloseDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'absCase');
        return $confirm->getHTML();
    }

    private function close(Procedure $case): string
    {
        if ($case->resubmitDay() !== null) {
            // an open follow-up is kept as a note, like "Erledigt"
            $this->statusNote($case, sprintf($this->txt('abs_resubmit_closed_note'), $case->resubmitDay()->format('d.m.Y')), $case->resubmitNote);
            $case->resubmitDate = '';
            $case->resubmitNote = '';
        }
        $case->status = Procedure::CLOSED;
        $this->procedures->save($case);
        $this->classes->touch($this->entryId);
        $this->message('success', $this->txt('abs_case_closed_msg'), true);
        $this->redirect('absCases');
    }

    // ---------------------------------------------------------------------
    // Letter assistant: step, date, days of absence, salutation
    // ---------------------------------------------------------------------

    private function letterForm(Procedure $case, ?ProcedureLetter $letter, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $form ??= $this->buildLetterForm($case, $letter);
        if ($form === null) {
            return $this->render($this->ui->messageBox()->info($this->txt('abs_letter_no_stages')));
        }
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->intro('abs_letter_info') . $this->render($form)
            // from "Brief schreiben": back to the letters to choose from
            . ($letter === null && $this->queryInt(WriteGui::P_STUDENT) > 0
                ? '<p>' . $this->render($this->ui->button()->standard('‹ ' . $this->txt('abs_write_back'), $this->ctrl->getLinkTarget($this->gui, 'absWrite'))) . '</p>'
                : '');
    }

    private function buildLetterForm(Procedure $case, ?ProcedureLetter $letter): ?\ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $class = $this->schoolClass();
        $student = $this->student($case);
        if ($student === null) {
            return null;
        }
        // age today (or on the date of the letter being edited): computed anew on every call
        $today = new \DateTimeImmutable('today');
        $minor = $student->isMinorOn($letter?->letterDay() ?? $today) ?? true;
        $group = $minor ? Stage::MINOR : Stage::ADULT;
        $options = [];
        $titles = [];
        $choose = false;
        foreach ($this->stages->forForm($class->formId, $group) as $stage) {
            if (!$stage->isLetter()) {
                continue;
            }
            $fixed = $stage->fixedSalutation();
            $choose = $choose || $fixed === null;
            // a step with a fixed salutation says so in its label
            $titles[(string) $stage->id] = $stage->title;
            $options[(string) $stage->id] = $this->stageHeading($group, $stage->position, $this->e($stage->title))
                . ($fixed !== null ? ' · ' . sprintf($this->txt('abs_letter_salutation_fixed'), $this->txt('abs_salutation_' . $fixed)) : '');
        }
        if ($options === []) {
            return null;
        }
        $field = $this->ui->input()->field();
        $p1 = $student->parent(1);
        // the teacher chooses only for steps without a fixed salutation (administration › step)
        $salutation = $field->radio($this->txt('abs_letter_salutation'), $this->txt('abs_letter_salutation_info'));
        foreach (ProcedureLetter::CHOICES as $s) {
            $salutation = $salutation->withOption($s, $this->txt('abs_salutation_' . $s));
        }
        $current = $letter?->salutation ?? $this->chosenSalutation($case);
        $current = in_array($current, ProcedureLetter::CHOICES, true) ? $current : 'neutral';
        // the recipient is fixed: minors parent 1, adults the student (decided on the letter date)
        $company = $this->toCompany();
        $to = $company
            // a name ending in a full stop ("GmbH & Co.") gets no second one
            ? preg_replace('/\.\.$/', '.', sprintf($this->txt('abs_letter_to_company'), $this->e($student->get('c_name') !== '' ? $student->get('c_name') : $this->txt('abs_letter_company_none'))))
            : ($minor && $p1 !== null
            ? sprintf($this->txt('abs_letter_to_parent1'), $this->e(trim($p1['first_name'] . ' ' . $p1['last_name'])))
            : sprintf($this->txt('abs_letter_to_student'), $this->e($student->firstName() . ' ' . $student->lastName())));
        // adults: the salutation comes from "Anrede" of the student list; the teacher chooses only if it is unclear
        $auto = $minor ? null : $this->autoSalutation($student);
        // the letter to the company has its own salutation (text block): nothing to choose
        $choose = $choose && !$company;
        if ($auto !== null && $choose) {
            $to .= ' ' . sprintf($this->txt('abs_letter_salutation_auto'), $this->txt('abs_salutation_' . $auto));
        }
        // a new letter: the days from the class book, visible as a proposal and changeable
        $book = $letter !== null ? null : ClassBookDays::forStudent($this->dic->database(), $this->objId(), $this->entryId, $student);
        $hint = ($book?->unexcused ?? []) !== [] ? ' ' . $this->txt('abs_letter_from_book') : '';
        $hint .= ($book?->open ?? []) !== [] ? ' ' . sprintf($this->txt('abs_letter_book_open'), ClassBookDays::text($book->open)) : '';
        $inputs = [
            'stage' => $field->select($this->txt('abs_case_step'), $options, $this->txt('abs_letter_stage_info'))
                ->withRequired(true)
                ->withValue(match (true) {
                    isset($options[(string) $letter?->stageId]) => (string) $letter->stageId,
                    isset($options[(string) $this->queryInt(self::P_STAGE)]) => (string) $this->queryInt(self::P_STAGE),
                    isset($options[(string) $this->suggestStage($case, $class->formId, $minor)]) => (string) $this->suggestStage($case, $class->formId, $minor),
                    default => (string) array_key_first($options),
                }),
            'date' => $field->dateTime($this->txt('abs_letter_date'), $this->txt('abs_letter_date_info'))
                ->withRequired(true)
                ->withValue($letter?->letterDay() ?? $today),
            'absences' => $field->textarea($this->txt('abs_letter_absences'), $this->txt('abs_letter_absences_info') . $hint)
                ->withValue($letter?->absences ?? ClassBookDays::text($book->unexcused ?? [])),
        ];
        // only one step to write (e.g. the letter to the company): no choice, its title is the heading
        $heading = $this->txt($letter === null ? 'abs_letter_new' : 'abs_letter_edit');
        if (count($options) === 1) {
            $only = (string) array_key_first($options);
            $inputs['stage'] = $field->hidden()->withValue($only);
            $heading = $this->e($titles[$only]);
        }
        if ($choose && $auto === null) {
            $inputs['salutation'] = $salutation->withValue($current);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        if ($letter !== null) {
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        }
        $action = $this->ctrl->getFormAction($this->gui, $letter === null ? 'absLetterCreate' : 'absLetterUpdate');
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        return $this->ui->input()->container()->form()->standard(
            $action,
            ['letter' => $field->section($inputs, $heading, $to)]
        )->withSubmitLabel($this->txt('abs_letter_to_check'));
    }

    /**
     * Name of a procedure step. The vocational school has one letter to the company, the same for minors and
     * adults: only its title, no number and no age group (user message 2026-12-27, "wording anpassen").
     */
    private function stageHeading(string $group, int $position, string $title): string
    {
        return $this->toCompany() ? $title : sprintf($this->txt('abs_stage_heading_' . $group), $position, $title);
    }

    /**
     * Vocational school (Administration › Bildungsgänge: "Berufsschule", or
     * automatic and most students have a company): the letters go to the
     * training company only (user decision 2026-12-27).
     */
    private function toCompany(): bool
    {
        return $this->vocational ??= !FullTime::isFullTime($this->dic->database(), $this->objId());
    }

    /** A draft follows the class as it is now; a sent letter keeps whom it went to. */
    private function applyRecipient(ProcedureLetter $letter): void
    {
        if ($letter->status === ProcedureLetter::DRAFT && $letter->isLetter()) {
            $letter->recipient = $this->toCompany() ? LetterValues::COMPANY : 'auto';
        }
    }

    /** @return list<string> labels of the company data the letter needs and the student list does not have */
    private function missingCompanyData(Student $student): array
    {
        $missing = [];
        foreach (['c_name' => 'abs_company_name', 'c_street' => 'abs_company_street', 'c_city' => 'abs_company_city'] as $field => $key) {
            if ($student->get($field) === '' && ($field !== 'c_city' || $student->get('c_postal_code') === '')) {
                $missing[] = $this->txt($key);
            }
        }
        return $missing;
    }

    /** "female"/"male" from the student's "Anrede", null if it is unclear (then the teacher chooses). */
    private function autoSalutation(Student $student): ?string
    {
        $gender = $student->gender();
        return in_array($gender, [Student::FEMALE, Student::MALE], true) ? $gender : null;
    }

    /** The salutation the teacher chose last in this procedure (asked once per student), else neutral. */
    private function chosenSalutation(Procedure $case): string
    {
        $chosen = 'neutral';
        foreach ($this->procedures->letters($case) as $l) {
            $stage = $this->stages->get($l->stageId);
            if (($stage === null || $stage->fixedSalutation() === null) && in_array($l->salutation, ProcedureLetter::CHOICES, true)) {
                $chosen = $l->salutation;
            }
        }
        return $chosen;
    }

    /** The next step: one after the last letter of the same group, else the first of the group. */
    private function suggestStage(Procedure $case, int $formId, bool $minor): int
    {
        $group = $minor ? Stage::MINOR : Stage::ADULT;
        $list = $this->stages->forForm($formId, $group);
        if ($list === []) {
            $other = $this->stages->forForm($formId, $minor ? Stage::ADULT : Stage::MINOR);
            return $other !== [] ? $other[0]->id : 0;
        }
        return LetterOffers::next($list, $this->procedures->letters($case), $group);
    }

    private function saveLetterForm(Procedure $case, ?ProcedureLetter $letter): string
    {
        $form = $this->buildLetterForm($case, $letter);
        if ($form === null) {
            return $this->letterForm($case, $letter);
        }
        $form = $form->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->letterForm($case, $letter, $form);
        }
        $values = $data['letter'];
        $stage = $this->stages->get((int) $values['stage']);
        if ($stage === null || !$stage->isLetter() || $stage->formId !== $this->schoolClass()->formId) {
            return $this->letterForm($case, $letter, $form);
        }
        $date = $values['date'] instanceof \DateTimeImmutable ? $values['date'] : new \DateTimeImmutable('today');
        $student = $this->student($case);
        $adult = $student !== null && $student->isMinorOn($date) === false;
        $salutation = $stage->fixedSalutation()
            ?? ($adult ? $this->autoSalutation($student) : null)
            ?? (in_array($values['salutation'] ?? '', ProcedureLetter::CHOICES, true) ? $values['salutation'] : 'neutral');
        if ($case->id === 0) {
            $case = $this->procedures->create($this->entryId, $case->studentId, $this->dic->user()->getId());
        }
        $letter ??= new ProcedureLetter(0, $case->id, 0, '', 0, '');
        $letter->stageId = $stage->id;
        $letter->group = $stage->group;
        $letter->position = $stage->position;
        $letter->stageTitle = $stage->title;
        $letter->letterDate = $date->format('Y-m-d');
        $letter->absences = trim((string) ($values['absences'] ?? ''));
        // "Teilweise anwesend" is no longer asked (user decision 2026-12-27); older letters keep what they have
        $letter->recipient = $this->toCompany() ? LetterValues::COMPANY : 'auto';
        $letter->salutation = $letter->recipient === LetterValues::COMPANY ? 'neutral' : $salutation;
        $id = $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $this->classes->touch($this->entryId);
        $this->ctrl->setParameter($this->gui, WriteGui::P_STUDENT, null);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $id);
        $this->redirect('absLetter');
    }

    // ---------------------------------------------------------------------
    // Check page
    // ---------------------------------------------------------------------

    private function check(Procedure $case, ProcedureLetter $letter, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $this->applyRecipient($letter);
        $student = $this->student($case);
        [$fields, $problem] = $this->templateFields($letter);
        $notes = [];
        if ($problem !== null) {
            $notes[] = $this->txt($problem);
        }
        $days = new AbsenceDays($letter->absences, $letter->letterDay());
        if ($days->invalid !== []) {
            $notes[] = sprintf($this->txt('abs_letter_days_invalid'), $this->e(implode(', ', $days->invalid)));
        }
        if ($student !== null && $fields !== [] && $letter->status === ProcedureLetter::DRAFT) {
            // no last name of the recipient: the letter uses the salutation without a name, say so before printing
            $addressee = LetterValues::addressee($student, $letter);
            if ($addressee['who'] === 'company') {
                // vocational school: only the company gets the letter, never the parents instead
                $missing = $this->missingCompanyData($student);
                if ($missing !== []) {
                    $companyText = sprintf($this->txt('abs_letter_company_missing'), $this->e(implode(', ', $missing)));
                    $companyBox = $this->ui->messageBox()->info($companyText)->withButtons([
                        $this->ui->button()->standard($this->txt('abs_letter_company_fix'), ReturnTo::link($this->gui, 'classes_show', 'absCases')),
                    ]);
                } elseif ((new \SchoolAdministration\School\TrainerSalutations($this->dic->database()))->isOpen($student->get('c_name'), $student->get('c_contact'), $student->get('c_contact_salutation'))) {
                    // salutation of the trainer unknown: neutral until it is chosen in "Betriebe" (nothing is guessed)
                    $companyBox = $this->ui->messageBox()->info($this->txt('abs_letter_trainer_open'))->withButtons([
                        $this->ui->button()->standard($this->txt('abs_letter_trainer_choose'), ReturnTo::link($this->gui, 'companies_show', 'absCases')),
                    ]);
                }
            } elseif (trim($addressee['last']) === '') {
                $parents = $addressee['who'] !== 'student';
                $notes[] = sprintf(
                    $this->txt($parents ? 'abs_letter_name_missing_parents' : 'abs_letter_name_missing'),
                    $this->e((new TextBlocks($this->dic->database(), $this->plugin))->get($parents ? 'sal_noname_parents' : 'sal_noname'))
                );
            }
        }
        $minor = $student?->isMinorOn($letter->letterDay());
        if ($minor !== null && ($minor ? Stage::MINOR : Stage::ADULT) !== $letter->group) {
            $notes[] = $this->txt($minor ? 'abs_letter_age_minor' : 'abs_letter_age_adult');
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $toolbar = $this->dic->toolbar();
        if ($fields !== []) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_docx'), $this->ctrl->getLinkTarget($this->gui, 'absLetterDocx')));
            if (PdfConverter::isAvailable()) {
                $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_pdf'), $this->ctrl->getLinkTarget($this->gui, 'absLetterPdf')));
            }
        }
        $closed = $case->status === Procedure::CLOSED;
        $draft = $letter->status === ProcedureLetter::DRAFT && !$closed;
        if ($draft) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_mark_sent'), $this->ctrl->getLinkTarget($this->gui, 'absLetterSent')));
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_edit'), $this->ctrl->getLinkTarget($this->gui, 'absLetterEdit')));
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_delete'), $this->ctrl->getLinkTarget($this->gui, 'absLetterDelete')));
        }
        if ($letter->status === ProcedureLetter::SENT && !$closed) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_cancel'), $this->ctrl->getLinkTarget($this->gui, 'absLetterCancel')));
        }
        if (!$closed) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('abs_letter_note_edit'), $this->ctrl->getLinkTarget($this->gui, 'absLetterNote')));
        }
        // the finished letter can be filed at any time, also of a sent letter or a closed procedure
        $filed = $student !== null ? (new WriteGui($this->gui, $this->plugin))->filedButton($student) : null;
        if ($filed !== null) {
            $toolbar->addComponent($filed);
        }
        $back = $this->ui->button()->standard($this->txt('abs_back_case'), $this->ctrl->getLinkTarget($this->gui, 'absCase'));
        $line = implode(' · ', array_filter([
            $student !== null ? $student->firstName() . ' ' . $student->lastName() : null,
            $this->stepLabel($letter),
            sprintf($this->txt('abs_letter_date_line'), $letter->letterDay()->format('d.m.Y')),
            sprintf($this->txt('abs_letter_days_line'), $days->count()),
            $this->stateLabel($letter),
        ]));
        $html = '<h3>' . $this->e($line) . '</h3>' . $this->intro(match ($letter->status) {
            ProcedureLetter::DRAFT => 'abs_check_info',
            ProcedureLetter::CANCELLED => 'abs_check_cancelled_info',
            default => 'abs_check_sent_info',
        });
        if (isset($companyBox)) {
            $html .= $this->render($companyBox);
        }
        if ($notes !== []) {
            $html .= $this->render($this->ui->messageBox()->info(implode(' ', $notes)));
        }
        if ($letter->note !== '') {
            $html .= $this->render($this->ui->listing()->descriptive([$this->txt('abs_step_note') => nl2br($this->e($letter->note))]));
        }
        $html .= $this->attachmentList($letter, !$closed);
        if ($fields !== []) {
            $rows = $this->values($case, $letter, $fields);
            $who = $student !== null ? LetterValues::addressee($student, $letter)['who'] : 'p1';
            $askInitials = $draft && $this->initials() === '' && $this->printsReference($rows);
            $askEmail = $draft && $this->printsEmptySpecial($rows, 'class_teacher_email');
            if ($askInitials || $askEmail) {
                // «ZEI» or «Email_L» would stay empty: entered right here, once per person
                $html .= $this->render($this->ui->messageBox()->info($this->txt($askInitials ? 'abs_initials_missing' : 'abs_letter_email_missing')))
                    . $this->render($this->initialsForm($case, $letter, $askInitials, $askEmail));
            }
            if ($draft && $student !== null) {
                // what only this letter knows (dates, deadlines): asked right here, above the preview
                $asked = array_filter($rows, fn(array $row): bool => $this->asked($row, $student));
                if ($asked !== []) {
                    $html .= '<h3>' . $this->e($this->txt('abs_letter_inputs')) . '</h3>' . $this->intro('abs_letter_inputs_info')
                        . $this->render($this->inputsForm($letter, $asked));
                }
            }
            $html .= '<h3>' . $this->e($this->txt('abs_preview')) . '</h3>' . $this->intro('abs_preview_info') . $this->preview($letter, $rows, $who);
            // values and their origin only on demand (collapsed); open after a failed save
            $html .= $this->collapsed(
                $this->txt($draft ? 'abs_letter_values_draft' : 'abs_letter_values_sent'),
                $draft ? $this->render($form ?? $this->correctionsForm($rows, $who, $student)) : $this->valuesTable($rows, $who),
                $form !== null
            );
        }
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $html . '<p>' . $this->render($back) . '</p>';
    }

    /** A note on a letter (draft or sent), e.g. "Brief kam zurück". */
    private function letterNoteForm(Procedure $case, ProcedureLetter $letter): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $action = $this->ctrl->getFormAction($this->gui, 'absLetterNoteSave');
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'letter' => $field->section([
                'note' => $field->textarea($this->txt('abs_step_note'), $this->txt('abs_letter_note_info'))->withValue($letter->note),
                'files' => $this->filesInput(),
            ], $this->e($this->stepLabel($letter)), $this->txt('abs_letter_note_section_info')),
        ])->withSubmitLabel($this->dic->language()->txt('save'));
    }

    private function letterNotePage(Procedure $case, ProcedureLetter $letter, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->render($form ?? $this->letterNoteForm($case, $letter));
    }

    private function saveLetterNote(Procedure $case, ProcedureLetter $letter): string
    {
        $form = $this->letterNoteForm($case, $letter)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->letterNotePage($case, $letter, $form);
        }
        $letter->note = trim((string) ($data['letter']['note'] ?? ''));
        $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $this->claimFiles($data['letter']['files'] ?? null, $case->id, $letter->id);
        $this->message('success', $this->txt('abs_note_saved'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $this->redirect('absLetter');
    }

    private function collapsed(string $title, string $html, bool $open): string
    {
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_letter_values');
        $accordion->setBehaviour($open ? \ilAccordionGUI::FORCE_ALL_OPEN : \ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem($this->e($title), $html);
        return $accordion->getHTML();
    }

    /** @param list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}> $rows */
    private function preview(ProcedureLetter $letter, array $rows, string $who): string
    {
        $template = $this->template($letter);
        if ($template === null) {
            return '';
        }
        $txt = fn(string $k): string => $this->txt($k);
        try {
            return FieldInfo::frame(LetterDocument::preview(
                $template[1],
                $template[0],
                $rows,
                static fn(int $i, string $value): string => isset($rows[$i]) ? FieldInfo::mark($rows[$i], $value, $who, $txt) : $value
            ));
        } catch (\Throwable) {
            return $this->render($this->ui->messageBox()->info($this->txt('abs_preview_failed')));
        }
    }

    /**
     * One section per part of the letter (recipient, letter, student …);
     * every field says what it is and where its value comes from.
     *
     * @param list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}> $rows
     */
    private function correctionsForm(array $rows, string $who, ?Student $student): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $txt = fn(string $k): string => $this->txt($k);
        $sections = [];
        foreach (FieldInfo::byGroup($rows) as $group => $groupRows) {
            $inputs = [];
            foreach ($groupRows as $i => $row) {
                if (($student !== null && $this->asked($row, $student)) || self::companyAddress($row, $who)) {
                    // in "Angaben für diesen Brief" above; the company's address comes from the student list
                    continue;
                }
                $byline = sprintf($this->txt('abs_fi_from'), FieldInfo::source($row['assignment'], $who, $txt))
                    . ' · ' . sprintf($this->txt('abs_fi_word_field'), Html::e($row['name']))
                    . ($row['corrected'] ? ' · ' . $this->txt('abs_check_corrected') : '');
                $label = Html::e(FieldInfo::label($row['assignment'], $txt));
                $input = str_contains($row['value'], "\n") ? $field->textarea($label, $byline) : $field->text($label, $byline);
                $inputs['f' . $i] = $input->withValue($row['value']);
            }
            if ($inputs !== []) {
                $sections['g_' . $group] = $field->section($inputs, $this->txt('abs_grp_' . $group));
            }
        }
        return $this->ui->input()->container()->form()->standard($this->ctrl->getFormAction($this->gui, 'absLetterSave'), $sections);
    }

    /**
     * Asked on the letter page above the preview: values only this letter
     * knows (next school day, deadlines, dates of an agreement), and
     * values the plugin cannot find (the date of an earlier letter not
     * recorded, a field the student list has no column for).
     *
     * @param array{assignment: FieldAssignment, computed: string, name: string} $row
     */
    /** Address and salutation of a letter to the company: changed in the student list, never in the letter. */
    private static function companyAddress(array $row, string $who): bool
    {
        return $who === 'company' && $row['assignment']->kind === FieldAssignment::SPECIAL
            && in_array($row['assignment']->param, LetterValues::ADDRESS_SPECIALS, true);
    }

    private function asked(array $row, Student $student): bool
    {
        $a = $row['assignment'];
        if ($a->kind === FieldAssignment::INPUT) {
            return true;
        }
        if ($row['computed'] !== '') {
            return false;
        }
        return $a->kind === FieldAssignment::STAGE_DATE
            || ($a->kind === FieldAssignment::SPECIAL && $a->param === 'absent_since')
            || ($a->kind === FieldAssignment::COLUMN && !LetterValues::hasColumn($student, $a->param !== '' ? $a->param : $row['name']));
    }

    /** Is the asked value a date (entered with a date field)? */
    private static function askedDate(FieldAssignment $a): bool
    {
        return $a->isDateInput() || $a->kind === FieldAssignment::STAGE_DATE || ($a->kind === FieldAssignment::SPECIAL && $a->param === 'absent_since');
    }

    /** @param array<int, array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, raw: string, instruction: string}> $asked */
    private function inputsForm(ProcedureLetter $letter, array $asked): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $txt = fn(string $k): string => $this->txt($k);
        $inputs = [];
        foreach ($asked as $i => $row) {
            $a = $row['assignment'];
            $own = $a->kind === FieldAssignment::COLUMN || in_array($a->param, ['date', 'text'], true);
            $label = Html::e($own ? str_replace('_', ' ', $row['name']) : FieldInfo::label($a, $txt));
            $byline = match (true) {
                $a->kind === FieldAssignment::STAGE_DATE => sprintf($this->txt('abs_input_stage_date_info'), (int) $a->param),
                $a->kind === FieldAssignment::COLUMN => sprintf($this->txt('abs_input_column_info'), Html::e($row['name'])),
                $a->kind === FieldAssignment::INPUT && $row['raw'] !== '' && $row['raw'] === LetterValues::proposal($a->param, $letter) => $this->txt('abs_input_proposal_info'),
                default => sprintf($this->txt('abs_input_free_info'), Html::e($row['name'])),
            };
            if (self::askedDate($a)) {
                $value = $a->kind === FieldAssignment::INPUT ? $row['raw'] : $row['value'];
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: \DateTimeImmutable::createFromFormat('!d.m.Y', $value) ?: null;
                $input = $field->dateTime($label, $byline);
                $inputs['f' . $i] = $date !== null ? $input->withValue($date) : $input;
                continue;
            }
            $inputs['f' . $i] = $field->text($label, $byline)->withValue($a->kind === FieldAssignment::INPUT ? $row['raw'] : $row['value']);
        }
        return $this->ui->input()->container()->form()->standard(
            $this->ctrl->getFormAction($this->gui, 'absLetterInputs'),
            ['inputs' => $field->section($inputs, $this->txt('abs_letter_inputs'))]
        )->withSubmitLabel($this->txt('abs_letter_inputs_save'));
    }

    private function saveInputs(Procedure $case, ProcedureLetter $letter): string
    {
        [$fields] = $this->templateFields($letter);
        $rows = $this->values($case, $letter, $fields);
        $student = $this->student($case);
        if ($student === null) {
            return $this->check($case, $letter);
        }
        $asked = array_filter($rows, fn(array $row): bool => $this->asked($row, $student));
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $form = $this->inputsForm($letter, $asked)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->check($case, $letter);
        }
        foreach ($asked as $i => $row) {
            $a = $row['assignment'];
            $value = $data['inputs']['f' . $i] ?? '';
            $key = $row['key'];
            if (self::askedDate($a)) {
                $date = $value instanceof \DateTimeImmutable ? $value : null;
                $value = $date === null ? '' : ($a->kind === FieldAssignment::INPUT ? $date->format('Y-m-d') : \SchoolAdministration\Letters\DateSwitch::format($date, $row['instruction']));
            }
            $value = trim((string) $value);
            if ($a->kind === FieldAssignment::COLUMN) {
                // a value of the student that is not in the list: for every letter of the procedure
                unset($case->corrections[$key]);
                if ($value !== '') {
                    $case->corrections[$key] = $value;
                }
                continue;
            }
            unset($letter->corrections[$key]);
            // the proposal is not stored: it follows the letter date and the days of absence
            if ($value !== '' && !($a->kind === FieldAssignment::INPUT && $value === LetterValues::proposal($a->param, $letter))) {
                $letter->corrections[$key] = $value;
            }
        }
        $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $this->procedures->save($case);
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->redirect('absLetter');
    }

    /** @param list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}> $rows */
    private function valuesTable(array $rows, string $who): string
    {
        $txt = fn(string $k): string => $this->txt($k);
        $records = [];
        foreach (FieldInfo::byGroup($rows) as $group => $groupRows) {
            foreach ($groupRows as $i => $row) {
                $records[] = [
                    'id' => (string) $i,
                    'data' => [
                        'group' => ListTable::text($this->txt('abs_grp_' . $group)),
                        'field' => ListTable::text(FieldInfo::label($row['assignment'], $txt)),
                        'value' => ListTable::multiline($row['value']),
                        'source' => ListTable::text(FieldInfo::source($row['assignment'], $who, $txt)),
                    ],
                ];
            }
        }
        $column = $this->ui->table()->column();
        return (new ListTable('xsa_abs_values', $this->txt('abs_check_fields'), [
            'group' => $column->text($this->txt('abs_check_group')),
            'field' => $column->text($this->txt('abs_check_field')),
            'value' => $column->text($this->txt('abs_check_value')),
            'source' => $column->text($this->txt('abs_check_source')),
        ], $records, 100))->render();
    }

    /** Initials for «ZEI»: the person who writes the letter (shared with the Blauer Brief), else the class settings. */
    private function initials(): string
    {
        $own = \SchoolAdministration\School\Initials::get($this->dic->user()->getId());
        return $own !== '' ? $own : $this->schoolClass()->teacherInitials;
    }

    /** @param list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}> $rows */
    private function printsReference(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['assignment']->kind === FieldAssignment::SPECIAL && $row['assignment']->param === 'reference' && $row['value'] === '') {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{assignment: FieldAssignment, value: string}> $rows */
    private function printsEmptySpecial(array $rows, string $param): bool
    {
        foreach ($rows as $row) {
            if ($row['assignment']->kind === FieldAssignment::SPECIAL && $row['assignment']->param === $param && $row['value'] === '') {
                return true;
            }
        }
        return false;
    }

    private function initialsForm(Procedure $case, ProcedureLetter $letter, bool $initials = true, bool $email = false): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        // which fields the form has, so that saving builds the same form
        $this->ctrl->setParameter($this->gui, 'xsa_ask', ($initials ? 'i' : '') . ($email ? 'e' : ''));
        $action = $this->ctrl->getFormAction($this->gui, 'absInitialsSave');
        $this->ctrl->setParameter($this->gui, 'xsa_ask', null);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        $field = $this->ui->input()->field();
        $inputs = [];
        if ($initials) {
            $inputs['initials'] = $field->text($this->txt('abs_initials'), $this->txt('abs_initials_info'))
                ->withRequired(true)
                ->withMaxLength(\SchoolAdministration\School\Initials::MAX);
        }
        if ($email) {
            $inputs['email'] = $field->text($this->txt('abs_letter_email'), $this->txt('abs_letter_email_info'))
                ->withRequired(true)
                ->withMaxLength(200)
                ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                    static fn($v): bool => \SchoolAdministration\School\LetterEmail::valid(trim((string) $v)),
                    $this->txt('abs_letter_email_invalid')
                ));
        }
        return $this->ui->input()->container()->form()->standard($action, $inputs)->withSubmitLabel($this->dic->language()->txt('save'));
    }

    private function saveInitials(Procedure $case, ProcedureLetter $letter): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $ask = $query->has('xsa_ask') ? $query->retrieve('xsa_ask', $this->dic->refinery()->kindlyTo()->string()) : 'i';
        // the form only had the fields that were missing; rebuild it the same way
        $form = $this->initialsForm($case, $letter, str_contains($ask, 'i'), str_contains($ask, 'e'))
            ->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (is_array($data)) {
            $userId = $this->dic->user()->getId();
            if (trim((string) ($data['initials'] ?? '')) !== '') {
                \SchoolAdministration\School\Initials::set($userId, (string) $data['initials']);
            }
            if (trim((string) ($data['email'] ?? '')) !== '') {
                \SchoolAdministration\School\LetterEmail::set($userId, (string) $data['email']);
            }
            $this->message('success', trim((string) ($data['initials'] ?? '')) !== '' ? $this->txt('abs_initials_saved') : $this->dic->language()->txt('msg_obj_modified'), true);
        }
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $this->redirect('absLetter');
    }

    private function saveCorrections(Procedure $case, ProcedureLetter $letter): string
    {
        [$fields] = $this->templateFields($letter);
        $rows = $this->values($case, $letter, $fields);
        $student = $this->student($case);
        $who = $student !== null ? LetterValues::addressee($student, $letter)['who'] : 'p1';
        $form = $this->correctionsForm($rows, $who, $student)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->check($case, $letter, $form);
        }
        foreach ($rows as $i => $row) {
            if (($student !== null && $this->asked($row, $student)) || self::companyAddress($row, $who)) {
                continue;
            }
            $value = (string) ($data['g_' . FieldInfo::group($row['assignment'])]['f' . $i] ?? '');
            $own = LetterValues::belongsToLetter($row['assignment']);
            if ($own) {
                unset($letter->corrections[$row['key']]);
            } else {
                unset($case->corrections[$row['key']]);
            }
            if ($value !== $row['computed']) {
                if ($own) {
                    $letter->corrections[$row['key']] = $value;
                } else {
                    $case->corrections[$row['key']] = $value;
                }
            }
        }
        $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $this->procedures->save($case);
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $this->redirect('absLetter');
    }

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @return list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}>
     */
    private function values(Procedure $case, ProcedureLetter $letter, array $fields): array
    {
        $this->applyRecipient($letter);
        $class = $this->schoolClass();
        $student = $this->student($case);
        if ($student === null) {
            return [];
        }
        $stageDates = [];
        foreach ($this->procedures->letters($case) as $l) {
            if ($l->id !== $letter->id && $l->group === $letter->group && $l->position < $letter->position && $l->status !== ProcedureLetter::CANCELLED) {
                $stageDates[$l->position] = $l->letterDay();
            }
        }
        $blocks = new TextBlocks($this->dic->database(), $this->plugin);
        $template = $this->template($letter);
        return LetterValues::compute(
            $fields,
            $this->stages->fields($letter->stageId) + FieldAssignment::suggest($fields, $letter->position),
            $student,
            $this->className($student),
            // the class teacher who writes the letter signs; the class settings only as fallback
            $class->teacherName !== '' ? $class->teacherName : trim($this->dic->user()->getFirstname() . ' ' . $this->dic->user()->getLastname()),
            $this->initials(),
            $letter,
            $stageDates,
            static fn(string $key): string => $blocks->get($key),
            $letter->corrections + $case->corrections,
            $template !== null ? \SchoolAdministration\Letters\Salutation::followingFields($template[1]) : [],
            (new \SchoolAdministration\School\TrainerSalutations($this->dic->database()))->chosen($student->get('c_name'), $student->get('c_contact')),
            \SchoolAdministration\School\LetterEmail::get($this->dic->user()->getId())
        );
    }

    /**
     * Merge fields of the step's Word template.
     *
     * @return array{0: list<array{name: string, instruction: string, hasResult: bool}>, 1: ?string} fields, language variable of a problem
     */
    private function templateFields(ProcedureLetter $letter): array
    {
        $template = $this->template($letter);
        if ($template === null) {
            return [[], 'abs_letter_no_template'];
        }
        $fields = TemplateFieldScanner::scan($template[1]);
        return [$fields, $fields === [] ? 'abs_fields_none' : null];
    }

    /** @return array{0: string, 1: string}|null file name and bytes of the step's Word template */
    private function template(ProcedureLetter $letter): ?array
    {
        $stage = $this->stages->get($letter->stageId);
        $template = $stage !== null && $stage->templateId > 0
            ? (new LetterTemplateRepository($this->dic->database(), AbsentModule::ID))->get($stage->templateId)
            : null;
        if ($template === null || strtolower(pathinfo((string) $template['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        return $files->exists($template['rid']) ? [(string) $template['file_name'], $files->getContent($template['rid'])] : null;
    }

    // ---------------------------------------------------------------------
    // Word / PDF, sent, delete
    // ---------------------------------------------------------------------

    /** Fills a copy of the template; the template itself is never changed. */
    private function download(bool $pdf, Procedure $case, ProcedureLetter $letter): string
    {
        $this->applyRecipient($letter);
        $template = $this->template($letter);
        if ($template === null) {
            $this->message('failure', $this->txt('abs_letter_no_template'), true);
            $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
            $this->redirect('absLetter');
        }
        [$bytes, $name] = $this->letterFile($case, $letter, $template);
        if ($pdf) {
            LetterFile::send($this->dic, (new PdfConverter())->toPdf($bytes, 'docx'), $name . '.pdf', 'application/pdf');
        }
        LetterFile::send($this->dic, $bytes, $name . '.docx', LetterFile::DOCX);
    }

    /**
     * The filled letter (Word) and its file name without extension.
     *
     * @param array{0: string, 1: string} $template
     * @return array{0: string, 1: string}
     */
    /**
     * The class in letters: the student's class from the uploaded list, else
     * the group of the object; never the title of the module entry.
     */
    private function className(?Student $student): string
    {
        return LetterFile::className([(string) $student?->get('class')], \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId()));
    }

    private function letterFile(Procedure $case, ProcedureLetter $letter, array $template): array
    {
        $bytes = LetterDocument::docx($template[1], $template[0], $this->values($case, $letter, TemplateFieldScanner::scan($template[1])));
        $student = $this->student($case);
        $name = LetterFile::name(
            $this->stages->get($letter->stageId)?->title ?? $this->txt('abs_case_step_short') . $letter->position,
            $this->className($student),
            trim($student?->lastName() . ' ' . $student?->firstName()),
            $letter->letterDay()->format('d.m.Y')
        );
        return [$bytes, $name];
    }

    /**
     * Keeps the letter as it was sent as an attachment of the letter (PDF
     * if the server can convert, else Word), so a later change of the
     * template or of the student list does not change what went out.
     */
    private function archiveSent(Procedure $case, ProcedureLetter $letter): bool
    {
        $template = $this->template($letter);
        if ($template === null) {
            return false;
        }
        [$bytes, $name] = $this->letterFile($case, $letter, $template);
        $extension = 'docx';
        if (PdfConverter::isAvailable()) {
            try {
                $bytes = (new PdfConverter())->toPdf($bytes, 'docx');
                $extension = 'pdf';
            } catch (\Throwable) {
                // the Word file is kept instead
            }
        }
        $this->attachments->addBytes($case->id, $letter->id, $bytes, $name . '.' . $extension, $this->dic->user()->getId());
        return true;
    }

    private function sentForm(Procedure $case, ProcedureLetter $letter, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        return $this->render($form ?? $this->buildSentForm($case, $letter));
    }

    private function buildSentForm(Procedure $case, ProcedureLetter $letter): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $action = $this->ctrl->getFormAction($this->gui, 'absLetterSentSave');
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        return $this->ui->input()->container()->form()->standard($action, ['sent' => $field->section([
            'date' => $field->dateTime($this->txt('abs_letter_sent_date'), $this->txt('abs_letter_sent_date_info'))
                ->withRequired(true)
                ->withValue(new \DateTimeImmutable('today')),
        ], $this->e($this->stepLabel($letter)), $this->txt('abs_letter_sent_info'))])->withSubmitLabel($this->txt('abs_letter_mark_sent'));
    }

    private function saveSent(Procedure $case, ProcedureLetter $letter): string
    {
        $this->applyRecipient($letter);
        $form = $this->buildSentForm($case, $letter)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->sentForm($case, $letter, $form);
        }
        $date = $data['sent']['date'] instanceof \DateTimeImmutable ? $data['sent']['date'] : new \DateTimeImmutable('today');
        $letter->status = ProcedureLetter::SENT;
        $letter->sentDate = $date->format('Y-m-d');
        $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $archived = $this->archiveSent($case, $letter);
        $this->classes->touch($this->entryId);
        $this->message('success', $this->txt($archived ? 'abs_letter_sent_archived_msg' : 'abs_letter_sent_msg'), true);
        $this->redirect('absCases');
    }

    /** A sent letter (only these can be cancelled). @return array{0: Procedure, 1: ProcedureLetter} */
    private function requireSent(): array
    {
        [$case, $letter] = $this->requireLetterKind();
        if ($letter->status !== ProcedureLetter::SENT) {
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
            $this->redirect('absLetter');
        }
        return [$case, $letter];
    }

    /** "Stornieren": the letter stays visible as cancelled and no longer counts as a step. */
    private function confirmCancel(Procedure $case, ProcedureLetter $letter): string
    {
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'absLetterCancelDo'));
        $confirm->setHeaderText($this->txt('abs_letter_cancel_confirm'));
        $confirm->addItem('letter', (string) $letter->id, $this->e($this->stepLabel($letter) . ' · ' . $letter->letterDay()->format('d.m.Y')));
        $confirm->setConfirm($this->txt('abs_letter_cancel'), 'absLetterCancelDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'absLetter');
        return $confirm->getHTML();
    }

    private function cancel(Procedure $case, ProcedureLetter $letter): string
    {
        $letter->status = ProcedureLetter::CANCELLED;
        $this->procedures->saveLetter($letter, $this->dic->user()->getId());
        $this->classes->touch($this->entryId);
        $this->message('success', $this->txt('abs_letter_cancelled'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $this->redirect('absLetter');
    }

    private function confirmDelete(Procedure $case, ProcedureLetter $letter): string
    {
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'absLetterDeleteDo'));
        $confirm->setHeaderText($this->txt('abs_letter_delete_confirm'));
        $confirm->addItem('letter', (string) $letter->id, $this->e($this->stepLabel($letter) . ' · ' . $letter->letterDay()->format('d.m.Y')));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'absLetterDeleteDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'absLetter');
        return $confirm->getHTML();
    }

    private function delete(Procedure $case, ProcedureLetter $letter): string
    {
        $this->attachments->deleteForLetter($letter->id);
        $this->procedures->deleteDraft($letter);
        $this->message('success', $this->txt('abs_letter_deleted'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** The procedure of the request (by attachment, entry or procedure) must not be closed. */
    private function requireNotClosed(): void
    {
        $case = match (true) {
            $this->queryInt(self::P_ATTACHMENT) > 0 => $this->requireAttachment()[0],
            $this->queryInt(self::P_LETTER) > 0 || ListTable::getRequestedId(self::NS_LETTERS) > 0 => $this->requireLetter()[0],
            default => $this->requireLetterCase(),
        };
        if ($case->status === Procedure::CLOSED) {
            $this->message('failure', $this->txt('abs_case_closed_readonly'), true);
            $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
            $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
            $this->redirect('absCase');
        }
    }

    private function requireCase(): Procedure
    {
        $id = $this->queryInt(self::P_CASE) ?: ListTable::getRequestedId(self::NS_CASES);
        $case = $id > 0 ? $this->procedures->get($this->entryId, $id) : null;
        if ($case === null) {
            $this->message('failure', $this->txt('abs_case_not_found'), true);
            $this->redirect('absCases');
        }
        return $case;
    }

    /**
     * For a new letter: from "Brief schreiben" also a student without a
     * procedure; it is only stored together with the letter.
     */
    private function requireLetterCase(): Procedure
    {
        $studentId = $this->queryInt(WriteGui::P_STUDENT);
        if ($studentId === 0 || $this->queryInt(self::P_CASE) > 0) {
            return $this->requireCase();
        }
        $student = $this->studentsById()[$studentId] ?? null;
        if ($student === null || !$student->present) {
            $this->redirect('absCases');
        }
        $this->ctrl->setParameter($this->gui, WriteGui::P_STUDENT, $studentId);
        return $this->procedures->openFor($this->entryId, $studentId) ?? new Procedure(0, $this->entryId, $studentId);
    }

    /** @return array{0: Procedure, 1: ProcedureLetter} */
    private function requireLetter(): array
    {
        $id = $this->queryInt(self::P_LETTER) ?: ListTable::getRequestedId(self::NS_LETTERS);
        $case = $id > 0 ? $this->procedures->procedureOfLetter($this->entryId, $id) : null;
        $letter = $case !== null ? $this->procedures->letter($case, $id) : null;
        if ($case === null || $letter === null) {
            $this->message('failure', $this->txt('abs_case_not_found'), true);
            $this->redirect('absCases');
        }
        return [$case, $letter];
    }

    /** A letter that may still be changed (a draft). @return array{0: Procedure, 1: ProcedureLetter} */
    private function requireDraft(): array
    {
        [$case, $letter] = $this->requireLetter();
        if ($letter->status !== ProcedureLetter::DRAFT) {
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
            $this->redirect('absLetter');
        }
        return [$case, $letter];
    }

    private function queryInt(string $name): int
    {
        $query = $this->dic->http()->wrapper()->query();
        // not a number (e.g. "other" for a step nobody planned) counts as 0
        $value = $query->has($name) ? trim($query->retrieve($name, $this->dic->refinery()->kindlyTo()->string())) : '';
        return ctype_digit($value) ? (int) $value : 0;
    }

    /** Kind of an unplanned entry asked for: note, talk, else an own step. */
    private function requestedKind(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $value = $query->has(self::P_STAGE) ? $query->retrieve(self::P_STAGE, $this->dic->refinery()->kindlyTo()->string()) : '';
        return match ($value) {
            self::NOTE => ProcedureLetter::KIND_NOTE,
            self::TALK => Stage::KIND_TALK,
            default => Stage::KIND_CUSTOM,
        };
    }

    /** @return array<int, Student> all students of the class (also archived) */
    private function studentsById(): array
    {
        $result = [];
        foreach ($this->students->byClass($this->entryId, $this->columnMap($this->schoolClass())) as $s) {
            $result[$s->id] = $s;
        }
        return $result;
    }

    private function student(Procedure $case): ?Student
    {
        return $this->studentsById()[$case->studentId] ?? null;
    }

    private function lastLetter(Procedure $case): ?ProcedureLetter
    {
        // a note is no step: it changes neither the state nor when the next step is due
        return ProcedureLetter::lastStep($this->procedures->letters($case));
    }

    /** Sent + the days of the step (else the school's default): when the next step is due. */
    private function nextDue(ProcedureLetter $letter): ?\DateTimeImmutable
    {
        $sent = $letter->sentDay();
        if ($letter->status !== ProcedureLetter::SENT || $sent === null) {
            return null;
        }
        $days = $this->stages->get($letter->stageId)?->nextDays ?? 0;
        return $sent->modify('+' . ($days > 0 ? $days : (new AbsentSettings())->nextDays()) . ' days');
    }

    private function ageLabel(?Student $student, \DateTimeImmutable $day): string
    {
        $minor = $student?->isMinorOn($day);
        return $minor === null ? '–' : $this->txt($minor ? 'abs_minor' : 'abs_adult');
    }

    private function stepLabel(ProcedureLetter $letter): string
    {
        // a step nobody planned has no number
        return $letter->position > 0
            ? $this->stageHeading($letter->group, $letter->position, $letter->stageTitle)
            : ($letter->stageTitle !== '' && !$letter->isNote() ? $letter->stageTitle : $this->txt('abs_kind_' . $letter->kind));
    }

    private function stateLabel(ProcedureLetter $letter): string
    {
        if (!$letter->isLetter()) {
            return sprintf($this->txt('abs_step_state_done'), $this->txt('abs_kind_' . $letter->kind), $letter->when());
        }
        return match ($letter->status) {
            ProcedureLetter::SENT => sprintf($this->txt('abs_letter_state_sent'), $letter->sentDay()?->format('d.m.Y') ?? ''),
            ProcedureLetter::CANCELLED => $this->txt('abs_letter_state_cancelled'),
            default => $this->txt('abs_letter_state_draft'),
        };
    }

    // ---------------------------------------------------------------------
    // Other kinds of steps: contact person, talk, own step, unplanned step
    // ---------------------------------------------------------------------

    /** @return array{0: Procedure, 1: ProcedureLetter} a letter; other steps open their own page */
    private function requireLetterKind(): array
    {
        [$case, $letter] = $this->requireLetter();
        if (!$letter->isLetter()) {
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
            $this->redirect('absStep');
        }
        return [$case, $letter];
    }

    /** @return array{0: Procedure, 1: ProcedureLetter} a recorded step that is not a letter */
    private function requireStep(): array
    {
        [$case, $letter] = $this->requireLetter();
        if ($letter->isLetter()) {
            $this->ctrl->setParameter($this->gui, self::P_LETTER, $letter->id);
            $this->redirect('absLetter');
        }
        return [$case, $letter];
    }

    /** @return list<Stage> the steps of the student's age group (today) */
    private function stagesFor(Procedure $case): array
    {
        $minor = $this->student($case)?->isMinorOn(new \DateTimeImmutable('today')) ?? true;
        return $this->stages->forForm($this->schoolClass()->formId, $minor ? Stage::MINOR : Stage::ADULT);
    }

    /** "Anderen Schritt wählen": every step of the age group and a step nobody planned. */
    private function nextFormComponent(Procedure $case): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $radio = $field->radio($this->txt('abs_case_step'), $this->txt('abs_next_info'));
        $first = null;
        foreach ($this->stagesFor($case) as $stage) {
            $radio = $radio->withOption(
                (string) $stage->id,
                $this->stageHeading($stage->group, $stage->position, $this->e($stage->title)),
                $this->txt('abs_kind_' . $stage->kind)
            );
            $first ??= (string) $stage->id;
        }
        $radio = $radio->withOption(self::TALK, $this->txt('abs_kind_talk'), $this->txt('abs_step_talk_info'))
            ->withOption(self::OTHER, $this->txt('abs_step_other'), $this->txt('abs_step_other_info'));
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $action = $this->ctrl->getFormAction($this->gui, 'absNextGo');
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'next' => $field->section(['stage' => $radio->withRequired(true)->withValue($first ?? self::OTHER)], $this->txt($this->toCompany() ? 'abs_case_other_entry' : 'abs_case_other_step'), $this->txt('abs_next_section_info')),
        ])->withSubmitLabel($this->txt('abs_next_go'));
    }

    private function nextForm(Procedure $case, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->render($form ?? $this->nextFormComponent($case));
    }

    private function nextGo(Procedure $case): string
    {
        $form = $this->nextFormComponent($case)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->nextForm($case, $form);
        }
        $choice = (string) $data['next']['stage'];
        $stage = in_array($choice, [self::OTHER, self::TALK], true) ? null : $this->stages->get((int) $choice);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_STAGE, $stage?->id ?? ($choice === self::TALK ? self::TALK : self::OTHER));
        $this->redirect($stage !== null && $stage->isLetter() ? 'absLetterNew' : 'absStepNew');
    }

    /** The step to record: the requested one of the school form, or null for a step nobody planned. */
    private function requestedStage(Procedure $case): ?Stage
    {
        $id = $this->queryInt(self::P_STAGE);
        foreach ($this->stagesFor($case) as $stage) {
            if ($stage->id === $id && !$stage->isLetter()) {
                return $stage;
            }
        }
        return null;
    }

    /**
     * Contact persons for the class's school form ("Ansprechpersonen"); inactive ones only if the step already names them,
     * only the step's function if it names one.
     *
     * @return array<string, string> id => "Name (Funktion)"
     */
    private function contactOptions(?Stage $stage, int $keep = 0): array
    {
        $formId = $this->schoolClass()->formId;
        $options = [];
        foreach ((new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database()))->contacts() as $c) {
            if ($c['id'] !== $keep && !$c['active']) {
                // inactive: not offered any more, but a step keeps its person
                continue;
            }
            if (($c['forms'] === [] || in_array($formId, $c['forms'], true))
                && ($stage === null || $stage->contactFunction === '' || mb_strtolower(trim($c['role'])) === mb_strtolower($stage->contactFunction))) {
                $options[(string) $c['id']] = $this->e($c['full_name'] . ($c['role'] !== '' ? ' (' . $c['role'] . ')' : ''));
            }
        }
        return $options;
    }

    private function stepForm(Procedure $case, ?ProcedureLetter $entry): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $stage = $entry !== null ? ($entry->stageId > 0 ? $this->stages->get($entry->stageId) : null) : $this->requestedStage($case);
        $kind = $entry?->kind ?? $stage?->kind ?? $this->requestedKind();
        $note = $kind === ProcedureLetter::KIND_NOTE;
        $inputs = [];
        if ($kind === Stage::KIND_CUSTOM && $stage === null && ($entry === null || $entry->stageId === 0)) {
            // a step nobody planned: the teacher names it (a talk is just "Gespräch")
            $inputs['title'] = $field->text($this->txt('abs_step_title'), $this->txt('abs_step_title_info'))
                ->withRequired(true)->withMaxLength(255)->withValue($entry?->stageTitle ?? '');
        }
        if ($note) {
            $inputs['title'] = $field->text($this->txt('abs_note_title'), $this->txt('abs_note_title_info'))
                ->withRequired(true)->withMaxLength(255)->withValue($entry?->stageTitle ?? '');
        }
        $when = $entry !== null
            ? new \DateTimeImmutable($entry->letterDate . ' ' . ($entry->time !== '' ? $entry->time : '00:00'))
            : new \DateTimeImmutable(date('Y-m-d H:i'));
        $inputs['date'] = $field->dateTime($this->txt('abs_step_date'), $this->txt('abs_step_date_info'))
            ->withUseTime(true)->withRequired(true)->withValue($when);
        if ($kind === Stage::KIND_CONTACT) {
            $options = $this->contactOptions($stage, $entry?->personId ?? 0);
            $select = $field->select($this->txt('abs_step_person'), $options, $this->txt($options === [] ? 'abs_step_person_none' : 'abs_step_person_info'));
            $inputs['person'] = isset($options[(string) $entry?->personId]) ? $select->withValue((string) $entry->personId) : $select;
        }
        if ($kind === Stage::KIND_TALK) {
            $inputs['participants'] = $field->text($this->txt('abs_step_participants'), $this->txt('abs_step_participants_info'))
                ->withMaxLength(255)->withValue($entry?->participants ?? '');
        }
        $inputs['note'] = $field->textarea($this->txt('abs_step_note'), $this->txt('abs_step_note_info'))->withValue($entry?->note ?? '');
        if ($note) {
            $inputs['note'] = $inputs['note']->withRequired(true);
        }
        $inputs['files'] = $this->filesInput();
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $entry?->id);
        $this->ctrl->setParameter($this->gui, self::P_STAGE, $entry === null ? ($stage?->id ?? match ($kind) {
            ProcedureLetter::KIND_NOTE => self::NOTE,
            Stage::KIND_TALK => self::TALK,
            default => self::OTHER,
        }) : null);
        $action = $this->ctrl->getFormAction($this->gui, $entry === null ? 'absStepCreate' : 'absStepUpdate');
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        $this->ctrl->setParameter($this->gui, self::P_STAGE, null);
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        $title = $stage !== null
            ? $this->stageHeading($stage->group, $stage->position, $stage->title)
            : ($kind === Stage::KIND_CUSTOM ? ($entry?->stageTitle ?: $this->txt('abs_step_other')) : $this->txt('abs_kind_' . $kind));
        return $this->ui->input()->container()->form()->standard($action, [
            'step' => $field->section($inputs, $this->e($title), $this->txt('abs_kind_' . $kind . '_info')),
        ])->withSubmitLabel($this->dic->language()->txt('save'));
    }

    private function stepPage(Procedure $case, ?ProcedureLetter $entry, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $student = $this->student($case);
        return '<h3>' . $this->e($student !== null ? $student->firstName() . ' ' . $student->lastName() : '') . '</h3>'
            . $this->render($form ?? $this->stepForm($case, $entry));
    }

    private function saveStep(Procedure $case, ?ProcedureLetter $entry): string
    {
        $form = $this->stepForm($case, $entry)->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->stepPage($case, $entry, $form);
        }
        $d = $data['step'];
        $moment = $d['date'] instanceof \DateTimeImmutable ? $d['date'] : new \DateTimeImmutable();
        $date = $moment->format('Y-m-d');
        if ($entry === null) {
            $stage = $this->requestedStage($case);
            $minor = $this->student($case)?->isMinorOn(new \DateTimeImmutable($date)) ?? true;
            $entry = new ProcedureLetter(
                0,
                $case->id,
                $stage?->id ?? 0,
                $stage?->group ?? ($minor ? Stage::MINOR : Stage::ADULT),
                $stage?->position ?? 0,
                $stage?->title ?? '',
                ProcedureLetter::SENT,
                kind: $stage?->kind ?? $this->requestedKind()
            );
        }
        if (isset($d['title'])) {
            $entry->stageTitle = trim((string) $d['title']);
        }
        $entry->letterDate = $date;
        $entry->sentDate = $date;
        $entry->time = $moment->format('H:i');
        $entry->status = ProcedureLetter::SENT;
        $entry->note = trim((string) ($d['note'] ?? ''));
        $entry->participants = trim((string) ($d['participants'] ?? ''));
        $entry->personId = (int) ($d['person'] ?? 0);
        $id = $this->procedures->saveLetter($entry, $this->dic->user()->getId());
        $this->claimFiles($d['files'] ?? null, $case->id, $id);
        $this->classes->touch($this->entryId);
        $this->message('success', $this->txt($entry->isNote() ? 'abs_note_saved' : 'abs_step_saved'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    private function showStep(Procedure $case, ProcedureLetter $entry): string
    {
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $entry->id);
        $closed = $case->status === Procedure::CLOSED;
        if (!$closed) {
            $toolbar = $this->dic->toolbar();
            $toolbar->addComponent($this->ui->button()->standard($this->dic->language()->txt('edit'), $this->ctrl->getLinkTarget($this->gui, 'absStepEdit')));
            $toolbar->addComponent($this->ui->button()->standard($this->dic->language()->txt('delete'), $this->ctrl->getLinkTarget($this->gui, 'absStepDelete')));
        }
        $this->ctrl->setParameter($this->gui, self::P_LETTER, null);
        $items = [
            $this->txt('abs_stage_kind') => $this->txt('abs_kind_' . $entry->kind),
            $this->txt('abs_step_date') => $entry->when(),
        ];
        if ($entry->isNote()) {
            $items[$this->txt('abs_note_title')] = $entry->stageTitle !== '' ? $entry->stageTitle : '–';
        }
        if ($entry->personId > 0) {
            $c = (new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database()))->contact($entry->personId);
            $items[$this->txt('abs_step_person')] = $c === null ? '–'
                : implode(' · ', array_filter([$c['full_name'], $c['role'], $c['email'], $c['phone']]));
        }
        if ($entry->participants !== '') {
            $items[$this->txt('abs_step_participants')] = $entry->participants;
        }
        $items[$this->txt('abs_step_note')] = $entry->note !== '' ? $entry->note : '–';
        $student = $this->student($case);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $back = $this->ui->button()->standard($this->txt('abs_back_case'), $this->ctrl->getLinkTarget($this->gui, 'absCase'));
        $this->ctrl->setParameter($this->gui, self::P_CASE, null);
        return '<h3>' . $this->e(implode(' · ', array_filter([$student !== null ? $student->firstName() . ' ' . $student->lastName() : null, $this->stepLabel($entry)]))) . '</h3>'
            . $this->render($this->ui->listing()->descriptive(array_map(fn(string $v): string => nl2br($this->e($v)), $items)))
            . $this->attachmentList($entry, !$closed)
            . '<p>' . $this->render($back) . '</p>';
    }

    private function confirmDeleteStep(Procedure $case, ProcedureLetter $entry): string
    {
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $entry->id);
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'absStepDeleteDo'));
        $confirm->setHeaderText($this->txt('abs_step_confirm_delete'));
        $confirm->addItem('step', (string) $entry->id, $this->e($this->stepLabel($entry) . ' · ' . $entry->letterDay()->format('d.m.Y')));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'absStepDeleteDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'absStep');
        return $confirm->getHTML();
    }

    private function deleteStep(Procedure $case, ProcedureLetter $entry): string
    {
        $this->attachments->deleteForLetter($entry->id);
        $this->procedures->deleteStep($entry);
        $this->message('success', $this->txt('abs_step_deleted'), true);
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->redirect('absCase');
    }

    // ---------------------------------------------------------------------
    // Attachments of a step, letter or note
    // ---------------------------------------------------------------------

    /** Files of an entry as core items (download, delete); '' without files. */
    /** @param bool $editable false on a closed procedure: download only */
    private function attachmentList(ProcedureLetter $entry, bool $editable): string
    {
        $files = $this->attachments->forLetter($entry->id);
        if ($files === []) {
            return '';
        }
        $items = [];
        foreach ($files as $a) {
            $this->ctrl->setParameter($this->gui, self::P_ATTACHMENT, $a['id']);
            $get = $this->ctrl->getLinkTarget($this->gui, 'absAttachGet');
            $delete = $this->ctrl->getLinkTarget($this->gui, 'absAttachDelete');
            $this->ctrl->setParameter($this->gui, self::P_ATTACHMENT, null);
            $items[] = $this->ui->item()->standard($this->ui->button()->shy($this->e($a['title']), $get))
                ->withProperties([
                    $this->txt('abs_attach_size') => \ilUtil::formatSize($a['size']),
                    $this->txt('abs_attach_added') => date('d.m.Y', $a['created']),
                ])
                // the letter as it was sent (locked) is never deleted by hand
                ->withActions($this->ui->dropdown()->standard(array_merge(
                    [$this->ui->button()->shy($this->txt('abs_attach_download'), $get)],
                    $editable && !$a['locked'] ? [$this->ui->button()->shy($this->dic->language()->txt('delete'), $delete)] : []
                )));
        }
        return $this->render($this->ui->panel()->listing()->standard($this->txt('abs_attachments'), [
            $this->ui->item()->group('', $items),
        ]));
    }

    /** The field "Anlagen" of a form: files go to the resource storage at once, the entry gets them on save. */
    private function filesInput(): \ILIAS\UI\Component\Input\Field\File
    {
        return $this->ui->input()->field()->file(
            new \ilSchoolAdministrationAttachmentUploadGUI(),
            $this->txt('abs_attachments'),
            sprintf($this->txt('abs_attach_file_info'), AttachmentRepository::MAX_BYTES / 1024 / 1024)
        )->withMaxFiles(10)->withMaxFileSize(AttachmentRepository::MAX_BYTES);
    }

    /** @param mixed $value value of the field "Anlagen" */
    private function claimFiles(mixed $value, int $caseId, int $letterId): void
    {
        $rids = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
        $this->attachments->claim($rids, $caseId, $letterId, $this->dic->user()->getId());
        $this->attachments->purgePending();
    }

    /**
     * The attachment of the request, checked against the class: its entry
     * must belong to a procedure of this class.
     *
     * @return array{0: Procedure, 1: ProcedureLetter, 2: array{id: int, case_id: int, letter_id: int, rid: string, title: string, size: int, created: int}}
     */
    private function requireAttachment(): array
    {
        $a = $this->attachments->get($this->queryInt(self::P_ATTACHMENT));
        $case = $a !== null ? $this->procedures->procedureOfLetter($this->entryId, $a['letter_id']) : null;
        $entry = $case !== null ? $this->procedures->letter($case, $a['letter_id']) : null;
        if ($a === null || $case === null || $entry === null || $case->id !== $a['case_id']) {
            $this->message('failure', $this->txt('abs_case_not_found'), true);
            $this->redirect('absCases');
        }
        return [$case, $entry, $a];
    }

    private function deliverAttachment(Procedure $case, ProcedureLetter $entry, array $attachment): string
    {
        $this->attachments->deliver($attachment);
        // only reached if the file is gone from the storage
        $this->message('failure', $this->txt('abs_attach_missing'), true);
        $this->backToEntry($case, $entry);
    }

    private function confirmDeleteAttachment(Procedure $case, ProcedureLetter $entry, array $attachment): string
    {
        $this->requireUnlocked($case, $entry, $attachment);
        $confirm = new \ilConfirmationGUI();
        // the attachment for "delete", its entry for "cancel"
        $this->ctrl->setParameter($this->gui, self::P_ATTACHMENT, $attachment['id']);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $entry->id);
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'absAttachDeleteDo'));
        $confirm->setHeaderText($this->txt('abs_attach_confirm_delete'));
        $confirm->addItem('attachment', (string) $attachment['id'], $this->e($attachment['title']));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'absAttachDeleteDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), $entry->isLetter() ? 'absLetter' : 'absStep');
        return $confirm->getHTML();
    }

    /** The letter as it was sent stays: it cannot be deleted by hand. */
    private function requireUnlocked(Procedure $case, ProcedureLetter $entry, array $attachment): void
    {
        if ($attachment['locked']) {
            $this->message('failure', $this->txt('abs_attach_locked'), true);
            $this->backToEntry($case, $entry);
        }
    }

    private function deleteAttachment(Procedure $case, ProcedureLetter $entry, array $attachment): string
    {
        $this->requireUnlocked($case, $entry, $attachment);
        $this->attachments->delete($attachment);
        $this->message('success', $this->txt('abs_attach_deleted'), true);
        $this->backToEntry($case, $entry);
    }

    /** Back to the page of a letter or step. */
    private function backToEntry(Procedure $case, ProcedureLetter $entry): never
    {
        $this->ctrl->setParameter($this->gui, self::P_CASE, $case->id);
        $this->ctrl->setParameter($this->gui, self::P_LETTER, $entry->id);
        $this->redirect($entry->isLetter() ? 'absLetter' : 'absStep');
    }
}
