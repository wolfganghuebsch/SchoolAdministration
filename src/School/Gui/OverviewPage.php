<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use ILIAS\UI\Component\Symbol\Icon\Standard;
use SchoolAdministration\Calendar\CalendarItem;
use SchoolAdministration\Calendar\CalendarSources;
use SchoolAdministration\Events\Event;
use SchoolAdministration\Events\EventRepository;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryVisibility;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\OverviewSource;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradesModule;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\Modules\Submissions\Data\Column;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\GuestDays;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\GuestDayPage;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\ClassOffices;
use SchoolAdministration\School\PollRepository;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;

/**
 * Tab "Übersicht", the start page of the object for its teachers (user
 * decision 2026-12-18): the class in one line, "Jetzt zu tun" (only what
 * concerns this person: polls, missing grades, open Klassengeschäfte, the
 * open steps of the modules (OverviewSource), ILIAS accounts to check), "Nächste Termine",
 * "Klassenämter" (class speaker, parent representatives and deputies;
 * changed by class teachers and the school management, mail to them) and
 * the numbers "Auf einen Blick". Rows to tap, calendar leaves, two columns
 * where there is room (user decision 2026-12-26): OverviewRows and
 * templates/css/overview.css.
 */
final class OverviewPage
{
    public const COMMANDS = ['showOverview', 'editOffices', 'saveOffices', 'mailParentReps', 'mailSpeakers'];
    private const NEXT_DATES = 5;
    /** core icon per module */
    private const ICONS = [
        TrainerConsultationDayModule::ID => Standard::GRP,
        SubmissionsModule::ID => Standard::TASK,
        GradesModule::ID => Standard::SVY,
        AbsentModule::ID => Standard::EXC,
        PromoRiskModule::ID => Standard::NOTA,
        ClassBookModule::ID => Standard::BLOG,
    ];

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
        if (in_array($cmd, ['editOffices', 'saveOffices'], true) && !$this->mayManage()) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->ctrl->redirect($this->gui, 'showOverview');
        }
        return match ($cmd) {
            'editOffices' => $this->officesForm()->getHTML(),
            'saveOffices' => $this->saveOffices(),
            'mailParentReps' => $this->mailParentReps(),
            'mailSpeakers' => $this->mailSpeakers(),
            default => $this->show(),
        };
    }

    private function objId(): int
    {
        return $this->gui->getModuleObjId();
    }

    private function refId(): int
    {
        return $this->gui->getModuleRefId();
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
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

    private function mayManage(): bool
    {
        return EventsTab::mayManage($this->refId(), $this->objId(), $this->userId());
    }

    private function students(): RecordEditor
    {
        return new RecordEditor($this->dic->database(), $this->objId(), $this->userId());
    }

    private static function day(string $date): string
    {
        return date('d.m.Y', (int) strtotime($date));
    }

    private function name(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
    }

    private function manageLink(string $cmd, string $param = '', int $value = 0): string
    {
        if ($param !== '') {
            $this->ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, $param, $value);
        }
        $link = $this->ctrl->getLinkTargetByClass(\ilSchoolAdministrationManageGUI::class, $cmd);
        if ($param !== '') {
            $this->ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, $param, null);
        }
        return $link;
    }

    private function entryLink(int $entryId): string
    {
        $this->ctrl->setParameterByClass(\ilSchoolAdministrationEntryGUI::class, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $entryId);
        $link = $this->ctrl->getLinkTargetByClass(\ilSchoolAdministrationEntryGUI::class, 'showEntry');
        $this->ctrl->setParameterByClass(\ilSchoolAdministrationEntryGUI::class, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, null);
        return $link;
    }

    /** @param string $class where the box stands, see overview.css */
    private function panel(string $class, string $title, string $html, string $foot = ''): string
    {
        $html .= $foot !== '' ? '<div class="xsa-ov-foot">' . $foot . '</div>' : '';
        return '<div class="' . $class . '">' . $this->render($this->ui->panel()->standard($title, $this->ui->legacy($html))) . '</div>';
    }

    /** Core icon without a text of its own: the module is named next to it. */
    private function icon(string $name): string
    {
        return $this->render($this->ui->symbol()->icon()->standard($name, '', 'medium'));
    }

    /**
     * One row of "Jetzt zu tun".
     *
     * @return array{date: string, until: bool, icon: string, title: string, detail: string, link: string}
     */
    private static function step(string $date, bool $until, string $icon, string $title, string $detail, string $link): array
    {
        return ['date' => $date, 'until' => $until, 'icon' => $icon, 'title' => $title, 'detail' => $detail, 'link' => $link];
    }

    // ---------------------------------------------------------------------
    // Page
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $items = [];
        try {
            $items = array_values(array_filter(
                (new CalendarSources($this->dic->database(), $this->plugin))->collect($this->objId(), false),
                fn(CalendarItem $i): bool => $i->usrId === $this->userId()
            ));
        } catch (\Throwable) {
            // the overview never breaks because of one module
        }
        // the modules tell their own dates and open steps (moduleWork()); from the calendar only what the person has to enter or vote
        $items = array_values(array_filter($items, static fn(CalendarItem $i): bool => !preg_match('/^(tcd|pr|abst|absr):/', $i->key)));
        [$steps, $dates] = $this->moduleWork();
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/overview.css');
        // the Bildungsgang first, right here (user decision 2026-12-27)
        $track = TrackChoice::missing($this->objId()) ? TrackChoice::box($this->gui, $this->plugin, $this->objId(), $this->refId(), 'showOverview') : '';
        return '<div class="xsa-ov">' . $this->headline() . $track . '<div class="xsa-ov-cols">'
            . '<div class="xsa-ov-col">' . $this->todo($items, $steps) . $this->offices() . '</div>'
            . '<div class="xsa-ov-col">' . $this->nextDates($dates) . $this->numbers() . '</div>'
            . '</div></div>';
    }

    /** Class, Bildungsgang, class teachers in one line. */
    private function headline(): string
    {
        $parts = [];
        $class = \ilObjSchoolAdministration::lookupClassTitle($this->objId());
        if ($class !== '') {
            $parts[] = $this->e($this->txt('ov_class')) . ' <b>' . $this->e($class) . '</b>';
        }
        $formId = $this->gui->getSchoolObject()->getSchoolFormId();
        if ($formId > 0) {
            $title = (new \SchoolAdministration\Modules\Absent\Data\SchoolFormRepository($this->dic->database()))->all()[$formId] ?? '';
            if ($title !== '') {
                $parts[] = $this->e($this->txt('ov_track')) . ' <b>' . $this->e($title) . '</b>';
            }
        }
        $leads = array_filter(array_map(fn(int $id): string => $this->name($id), Staff::classTeachers($this->objId())));
        if ($leads !== []) {
            $parts[] = $this->e($this->txt('ov_class_teacher')) . ' <b>' . $this->e(implode(', ', $leads)) . '</b>';
        }
        return $parts === [] ? '' : '<p class="xsa-ov-head">' . implode(' · ', $parts) . '</p>';
    }

    /**
     * What the modules report for the entries this person sees in the tab
     * "Inhalt" (user decision 2026-12-26), whoever is in the Kollegium.
     *
     * @return array{0: list<array{date: string, until: bool, icon: string, title: string, detail: string, link: string}>, 1: list<array{0: string, 1: string, 2: string, 3: string}>} rows of "Jetzt zu tun" and of "Nächste Termine"
     */
    private function moduleWork(): array
    {
        $write = $this->dic->access()->checkAccess('write', '', $this->refId());
        $entries = EntryVisibility::filter((new EntryRepository($this->dic->database()))->getByObject($this->objId()), $write, $this->userId(), $this->plugin);
        $today = date('Y-m-d');
        $steps = [];
        $dates = [];
        foreach ($entries as $entry) {
            $module = ModuleRegistry::get($entry->module, $this->plugin);
            if (!$module instanceof OverviewSource || !ModuleRegistry::isEnabled($entry->module)) {
                continue;
            }
            try {
                $link = $this->entryLink($entry->id);
                $name = $this->txt($module->getTitleLangKey());
                foreach ($module->openSteps($entry, $this->userId()) as $step) {
                    $steps[] = self::step($step['date'], $step['until'] ?? false, self::ICONS[$entry->module] ?? Standard::TASK, $entry->title, $name . ' · ' . $step['text'], $link);
                }
                foreach ($module->overviewDates($entry) as $d) {
                    if ($d['date'] >= $today) {
                        $dates[] = [$d['date'], $d['title'], $this->longDay($d['date']) . ($d['time'] !== '' ? ', ' . $d['time'] : '') . ' · ' . $name, $link];
                    }
                }
            } catch (\Throwable $e) {
                // the overview never breaks because of one entry
                $this->dic->logger()->root()->warning('xsa: overview of entry ' . $entry->id . ': ' . $e->getMessage());
            }
        }
        // consultation days of other classes: to agree, or taking part (user decision 2026-12-26)
        $module = ModuleRegistry::get(TrainerConsultationDayModule::ID, $this->plugin);
        foreach (GuestDays::upcoming($this->dic->database(), $this->objId()) as $day) {
            $entry = $day['entry'];
            $link = GuestDayPage::link($this->gui, $entry->id);
            $host = sprintf($this->txt('tcd_guest_by'), \ilObjSchoolAdministration::lookupClassTitle($entry->objId));
            if ($day['state'] === DayClasses::ASKED) {
                if ($this->mayManage()) {
                    $steps[] = self::step((string) $entry->eventDate, false, self::ICONS[TrainerConsultationDayModule::ID], $entry->title, $this->txt('tcd_guest_todo') . ' · ' . $host, $link);
                }
            } elseif ($entry->eventDate !== null) {
                $dates[] = [$entry->eventDate, $entry->title, $this->longDay($entry->eventDate) . ' · ' . $this->txt($module->getTitleLangKey()) . ' · ' . $host, $link];
            }
        }
        return [$steps, $dates];
    }

    /** A poll to vote in or grades to enter, named like the rows of the modules. */
    private function ownStep(CalendarItem $item): array
    {
        $db = $this->dic->database();
        [$kind, $id] = explode(':', $item->key) + [1 => '0'];
        if ($kind === 'poll') {
            $title = (new PollRepository($db))->get((int) $id, $this->objId())?->question ?? $item->title;
            return self::step($item->date, true, Standard::POLL, $title, $this->txt('ov_poll') . ' · ' . $this->txt('ov_poll_open'), $this->manageLink('polls_view', 'xsa_poll_id', (int) $id));
        }
        $link = $item->entryId > 0 ? $this->entryLink($item->entryId) : '';
        if ($kind === 'grd') {
            $repo = new QueryRepository($db);
            $query = $repo->get($item->entryId);
            $missing = $query === null ? 0 : array_sum($repo->missingByMember($query)[$this->userId()] ?? []);
            $title = (new EntryRepository($db))->get($item->entryId, $this->objId())?->title ?? $item->title;
            return self::step($item->date, true, self::ICONS[GradesModule::ID], $title, $this->txt('mod_grades') . ' · ' . sprintf($this->txt('ov_grd_own'), $missing), $link);
        }
        return self::step($item->date, true, self::ICONS[SubmissionsModule::ID], $item->title, $this->txt('mod_submissions'), $link);
    }

    /**
     * @param list<CalendarItem> $items
     * @param list<array{date: string, until: bool, icon: string, title: string, detail: string, link: string}> $steps
     */
    private function todo(array $items, array $steps): string
    {
        $rows = [...array_map($this->ownStep(...), $items), ...$this->openSubmissions(), ...$steps];
        $accounts = $this->accountsToCheck();
        if ($accounts > 0) {
            $rows[] = self::step('', false, Standard::USR, $this->txt('acc_box_button'), sprintf($this->txt('ov_acc_open'), $accounts), $this->manageLink('accounts_show'));
        }
        // made with the tab of a group: nobody was asked for the programme
        usort($rows, static fn(array $a, array $b): int => [$a['date'] === '', $a['date']] <=> [$b['date'] === '', $b['date']]);
        $today = date('Y-m-d');
        $html = $rows === []
            ? OverviewRows::nothing($this->txt('ov_todo_none'), true)
            : OverviewRows::list(array_map(function (array $r) use ($today): string {
                $day = $r['date'] !== '' ? self::day($r['date']) : '';
                $due = $day !== '' && $r['until'] ? sprintf($this->txt('ov_until'), $day) : $day;
                return OverviewRows::todo($this->icon($r['icon']), $r['title'], $r['detail'], $due, OverviewRows::isSoon($r['date'], $today), $r['link']);
            }, $rows));
        return $this->panel('xsa-ov-todo', $this->txt('ov_todo'), $html);
    }

    /** @return list<array{date: string, until: bool, icon: string, title: string, detail: string, link: string}> Klassengeschäfte with open students, for who ticks them */
    private function openSubmissions(): array
    {
        $db = $this->dic->database();
        $repo = new SubmissionRepository($db);
        $manage = $this->mayManage();
        $students = null;
        $rows = [];
        foreach ((new EntryRepository($db))->getByObject($this->objId()) as $entry) {
            if ($entry->module !== SubmissionsModule::ID || !$entry->online || !\SchoolAdministration\Module\ModuleRegistry::isEnabled($entry->module)) {
                continue;
            }
            $s = $repo->get($entry->id);
            // only announced ones (a draft is nobody's to do yet)
            if ($s === null || $s->sent === 0 || (!$manage && $s->createdBy !== $this->userId())) {
                continue;
            }
            $students ??= $this->students()->students();
            $columns = $repo->columns($entry->id);
            $ticks = $repo->ticks($entry->id);
            $texts = $repo->notes($entry->id);
            // per column what is missing and for how many ("Kopiergeld: 10 offen")
            $perColumn = [];
            foreach ($students as $st) {
                foreach (Column::missing($columns, $ticks, $texts, $st->id) as $c) {
                    $perColumn[$c->id] = ($perColumn[$c->id] ?? 0) + 1;
                }
            }
            if ($perColumn !== []) {
                $default = $this->txt('sbm_col_done');
                $parts = [];
                foreach ($columns as $c) {
                    if (isset($perColumn[$c->id])) {
                        $parts[] = $c->label($default) . ': ' . sprintf($this->txt('ov_sbm_open'), $perColumn[$c->id]);
                    }
                }
                $rows[] = self::step((string) ($s->deadline ?? ''), true, self::ICONS[SubmissionsModule::ID], $entry->title, $this->txt('mod_submissions') . ' · ' . implode(', ', $parts), $this->entryLink($entry->id));
            }
        }
        return $rows;
    }

    private function accountsToCheck(): int
    {
        if (!$this->mayManage()) {
            return 0;
        }
        $links = new AccountLinks($this->dic->database(), $this->objId());
        return $links->sources() === [] ? 0 : count($links->openKeys());
    }

    /** "Freitag, 01.01.2027" */
    private function longDay(string $date): string
    {
        return $this->weekday($date) . ', ' . self::day($date);
    }

    private function weekday(string $date): string
    {
        $this->dic->language()->loadLanguageModule('dateplaner');
        return $this->dic->language()->txt(substr(date('D', (int) strtotime($date)), 0, 2) . '_long');
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $moduleDates day, title, detail, link; see moduleWork() */
    private function nextDates(array $moduleDates): string
    {
        $today = date('Y-m-d');
        $rows = [];
        foreach ((new EventRepository($this->dic->database()))->byObject($this->objId()) as $event) {
            /** @var Event $event */
            if (!$event->isPast($today)) {
                $rows[] = [$event->day(), $event->title . ($event->location !== '' ? ' (' . $event->location . ')' : ''), $this->weekday($event->day()) . ', ' . $event->periodText(), ''];
            }
        }
        array_push($rows, ...$moduleDates);
        usort($rows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $list = [];
        foreach (array_slice($rows, 0, self::NEXT_DATES) as [$day, $title, $detail, $link]) {
            $time = (int) strtotime($day);
            $list[] = OverviewRows::date($this->dic->language()->txt('month_' . date('m', $time) . '_short'), date('d', $time), $title, $detail, $link);
        }
        $html = $list === [] ? OverviewRows::nothing($this->txt('ov_dates_none'), false) : OverviewRows::list($list);
        return $this->panel('xsa-ov-dates', $this->txt('ov_dates'), $html, $this->render($this->ui->button()->standard($this->txt('ov_all_dates'), $this->manageLink('events_show'))));
    }

    // ---------------------------------------------------------------------
    // Klassenämter
    // ---------------------------------------------------------------------

    /** @return array<string, array{name: string, phone: string, email: string, student: ?Student}> office => shown holder */
    private function holders(): array
    {
        $editor = $this->students();
        $result = [];
        foreach ((new ClassOffices($this->dic->database(), $this->objId()))->all() as $office => $h) {
            $student = $h['student_id'] > 0 ? $editor->student($h['student_id']) : null;
            // a student who left holds no office any more
            if ($student !== null && $editor->isArchived($h['student_id'])) {
                continue;
            }
            $name = $h['name'];
            if (in_array($office, ClassOffices::STUDENT_OFFICES, true)) {
                // the name always from the class list (a correction there applies at once)
                $name = $student !== null ? trim($student->firstName() . ' ' . $student->lastName()) : $name;
            }
            if ($name === '') {
                continue;
            }
            $result[$office] = ['name' => $name, 'phone' => $h['phone'], 'email' => $h['email'], 'student' => $student];
        }
        return $result;
    }

    private function offices(): string
    {
        $holders = $this->holders();
        $rows = '';
        foreach ([...ClassOffices::STUDENT_OFFICES, ...ClassOffices::PARENT_OFFICES] as $office) {
            $h = $holders[$office] ?? null;
            $contact = $h === null ? '' : OverviewRows::phone($h['phone'])
                . implode('', array_map(fn(string $m): string => '<a href="mailto:' . $this->e($m) . '">' . $this->e($m) . '</a>', \SchoolAdministration\School\Contacts::emails([$h['email']])));
            $rows .= OverviewRows::person(
                $this->txt(str_ends_with($office, '_dep') ? 'ov_office_dep' : 'ov_office_' . $office),
                $h['name'] ?? '',
                $this->txt('ov_office_none'),
                $contact
            );
        }
        $html = '<ul class="xsa-ov-people">' . $rows . '</ul>';
        $buttons = [];
        if (array_intersect_key($holders, array_flip(ClassOffices::PARENT_OFFICES)) !== []) {
            $buttons[] = $this->ui->button()->standard($this->txt('ov_mail_parents'), $this->ctrl->getLinkTarget($this->gui, 'mailParentReps'));
        }
        if (array_intersect_key($holders, array_flip(ClassOffices::STUDENT_OFFICES)) !== []) {
            $buttons[] = $this->ui->button()->standard($this->txt('ov_mail_speakers'), $this->ctrl->getLinkTarget($this->gui, 'mailSpeakers'));
        }
        if ($this->mayManage()) {
            $buttons[] = $this->ui->button()->standard($this->dic->language()->txt('edit'), $this->ctrl->getLinkTarget($this->gui, 'editOffices'));
        }
        return $this->panel('xsa-ov-offices', $this->txt('ov_offices'), $html, $buttons !== [] ? $this->render($buttons) : '');
    }

    /** @return array<string, string> "" + student id => name */
    private function studentOptions(): array
    {
        $options = ['0' => $this->txt('ov_office_nobody')];
        foreach ($this->students()->students() as $s) {
            $options[(string) $s->id] = trim($s->lastName() . ', ' . $s->firstName(), ', ');
        }
        return $options;
    }

    /** @return array<string, string> "<student>-<n>" => "Parent (child)" */
    private function parentOptions(): array
    {
        $options = ['' => $this->txt('ov_office_by_hand')];
        foreach (\SchoolAdministration\School\Contacts::parents($this->students()->students()) as $p) {
            $options[$p['id']] = $p['name'] . ' (' . $p['child'] . ')';
        }
        return $options;
    }

    private function officesForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveOffices'));
        $form->setTitle($this->txt('ov_offices'));
        $form->setDescription($this->txt('ov_offices_info'));
        $saved = (new ClassOffices($this->dic->database(), $this->objId()))->all();
        $students = $this->studentOptions();
        foreach (ClassOffices::STUDENT_OFFICES as $office) {
            $select = new \ilSelectInputGUI($this->txt('ov_office_' . $office), $office);
            $select->setOptions($students);
            $select->setValue((string) ($saved[$office]['student_id'] ?? 0));
            $form->addItem($select);
        }
        $parents = $this->parentOptions();
        foreach (ClassOffices::PARENT_OFFICES as $office) {
            $header = new \ilFormSectionHeaderGUI();
            $header->setTitle($this->txt('ov_office_' . $office));
            $form->addItem($header);
            $h = $saved[$office] ?? null;
            $pick = new \ilSelectInputGUI($this->txt('ov_office_pick'), $office . '_pick');
            $pick->setOptions($parents);
            $pick->setValue($h !== null && $h['student_id'] > 0 ? $h['student_id'] . '-' . $h['parent_n'] : '');
            $pick->setInfo($this->txt('ov_office_pick_info'));
            $form->addItem($pick);
            foreach (['name' => 255, 'phone' => 100, 'email' => 255] as $field => $max) {
                $input = new \ilTextInputGUI($this->txt('ov_office_' . $field), $office . '_' . $field);
                $input->setMaxLength($max);
                $input->setValue($h[$field] ?? '');
                $form->addItem($input);
            }
        }
        $form->addCommandButton('saveOffices', $this->dic->language()->txt('save'));
        $form->addCommandButton('showOverview', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function saveOffices(): string
    {
        $form = $this->officesForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $offices = new ClassOffices($this->dic->database(), $this->objId());
        $editor = $this->students();
        foreach (ClassOffices::STUDENT_OFFICES as $office) {
            $id = (int) $form->getInput($office);
            $offices->set($office, $editor->student($id) !== null ? $id : 0, 0, '', '', '');
        }
        $saved = $offices->all();
        foreach (ClassOffices::PARENT_OFFICES as $office) {
            $name = trim((string) $form->getInput($office . '_name'));
            $phone = trim((string) $form->getInput($office . '_phone'));
            $email = trim((string) $form->getInput($office . '_email'));
            $studentId = 0;
            $n = 0;
            $pick = (string) $form->getInput($office . '_pick');
            if (preg_match('/^(\d+)-([12])$/', $pick, $m) && ($student = $editor->student((int) $m[1])) !== null && ($p = $student->parent((int) $m[2])) !== null) {
                $studentId = (int) $m[1];
                $n = (int) $m[2];
                $old = $saved[$office] ?? null;
                // a parent newly chosen: name, phone and e-mail from the class list; changed by hand they stay
                if ($old === null || $old['student_id'] !== $studentId || $old['parent_n'] !== $n) {
                    $name = trim($p['first_name'] . ' ' . $p['last_name']);
                    $phone = $p['phone'] !== '' ? $p['phone'] : $p['mobile'];
                    $email = $p['email'];
                }
            }
            $offices->set($office, $studentId, $n, $name, $phone, $email);
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('ov_offices_saved'), true);
        $this->ctrl->redirect($this->gui, 'showOverview');
    }

    /** ILIAS mail editor: the e-mail addresses of the parent representatives in Bcc. */
    private function mailParentReps(): never
    {
        $bcc = [];
        $missing = [];
        foreach ($this->holders() as $office => $h) {
            if (!in_array($office, ClassOffices::PARENT_OFFICES, true)) {
                continue;
            }
            // the field may hold several addresses ("a@x.de; b@y.de")
            $emails = \SchoolAdministration\School\Contacts::emails([$h['email']]);
            if ($emails !== []) {
                array_push($bcc, ...$emails);
            } else {
                $missing[] = $h['name'];
            }
        }
        MailLink::open($this->gui, 'showOverview', [], array_values(array_unique($bcc)), $missing, $this->plugin);
    }

    /** ILIAS mail editor: the confirmed ILIAS accounts of the class speakers. */
    private function mailSpeakers(): never
    {
        $links = (new AccountLinks($this->dic->database(), $this->objId()))->confirmed();
        $to = [];
        $missing = [];
        foreach ($this->holders() as $office => $h) {
            if (!in_array($office, ClassOffices::STUDENT_OFFICES, true) || $h['student'] === null) {
                continue;
            }
            $login = isset($links[$h['student']->id]) ? (string) \ilObjUser::_lookupLogin($links[$h['student']->id]) : '';
            if ($login !== '') {
                $to[] = $login;
            } else {
                $missing[] = $h['name'];
            }
        }
        MailLink::open($this->gui, 'showOverview', array_values(array_unique($to)), [], $missing, $this->plugin);
    }

    // ---------------------------------------------------------------------
    // Numbers
    // ---------------------------------------------------------------------

    private function numbers(): string
    {
        $db = $this->dic->database();
        $parts = [
            OverviewRows::number($this->txt('ov_n_students'), count($this->students()->students())),
            OverviewRows::number($this->txt('ov_n_teachers'), count((new \SchoolAdministration\Config\TeacherRepository($db, $this->objId()))->all())),
            OverviewRows::number($this->txt('ov_n_entries'), count((new EntryRepository($db))->getByObject($this->objId()))),
        ];
        return $this->panel('xsa-ov-numbers', $this->txt('ov_numbers'), '<ul class="xsa-ov-count">' . implode('', $parts) . '</ul>');
    }
}
