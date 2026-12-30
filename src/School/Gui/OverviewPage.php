<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Events\Event;
use SchoolAdministration\Events\EventRepository;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\GuestDayPage;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\ClassOffices;
use SchoolAdministration\School\OpenWork;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Html;

/**
 * Tab "Übersicht", the start page of the object for its teachers (user
 * decision 2026-12-18): the class in one line, "Jetzt zu tun" (only what
 * concerns this person, see OpenWork), "Nächste Termine",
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

    // ---------------------------------------------------------------------
    // Page
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $work = new OpenWork($this->dic->database(), $this->plugin, $this->objId(), $this->refId(), $this->userId());
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/overview.css');
        // the Bildungsgang first, right here (user decision 2026-12-27)
        $track = TrackChoice::missing($this->objId()) ? TrackChoice::box($this->gui, $this->plugin, $this->objId(), $this->refId(), 'showOverview') : '';
        return '<div class="xsa-ov">' . $this->headline() . $track . '<div class="xsa-ov-cols">'
            . '<div class="xsa-ov-col">' . $this->todo($work->steps()) . $this->offices() . '</div>'
            . '<div class="xsa-ov-col">' . $this->nextDates($work->dates()) . $this->numbers() . '</div>'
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

    /** Where a row leads to, see OpenWork. */
    private function link(string $kind, int $id): string
    {
        return match ($kind) {
            OpenWork::ENTRY => $this->entryLink($id),
            OpenWork::DAY => GuestDayPage::link($this->gui, $id),
            OpenWork::POLL => $this->manageLink('polls_view', PollsTab::PARAM, $id),
            OpenWork::ACCOUNTS => $this->manageLink('accounts_show'),
            default => '',
        };
    }

    /** @param list<array{date: string, until: bool, icon: string, title: string, detail: string, kind: string, id: int}> $rows */
    private function todo(array $rows): string
    {
        $today = date('Y-m-d');
        $html = $rows === []
            ? OverviewRows::nothing($this->txt('ov_todo_none'), true)
            : OverviewRows::list(array_map(function (array $r) use ($today): string {
                $day = $r['date'] !== '' ? self::day($r['date']) : '';
                $due = $day !== '' && $r['until'] ? sprintf($this->txt('ov_until'), $day) : $day;
                return OverviewRows::todo($this->icon($r['icon']), $r['title'], $r['detail'], $due, OverviewRows::isSoon($r['date'], $today), $this->link($r['kind'], $r['id']));
            }, $rows));
        return $this->panel('xsa-ov-todo', $this->txt('ov_todo'), $html);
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

    /** @param list<array{date: string, title: string, time: string, about: string, kind: string, id: int}> $moduleDates see OpenWork */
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
        foreach ($moduleDates as $d) {
            $rows[] = [$d['date'], $d['title'], $this->longDay($d['date']) . ($d['time'] !== '' ? ', ' . $d['time'] : '') . ' · ' . $d['about'], $this->link($d['kind'], $d['id'])];
        }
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
            $select->setOptions(Html::options($students));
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
            $pick->setOptions(Html::options($parents));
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
