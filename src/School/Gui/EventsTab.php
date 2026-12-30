<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Events\Event;
use SchoolAdministration\Events\EventCalendar;
use SchoolAdministration\Events\EventMailer;
use SchoolAdministration\Events\EventRepository;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Termine › Termine (user decision 2026-12-18): the appointments of the
 * object as a list (from today; "Vergangene anzeigen"). Every teacher of
 * the object adds them; the person who made one, the class teachers and
 * the school management change and delete it. When adding one chooses
 * whether it is also written into the calendar of a linked group/course
 * (needs the core right there) or the school calendar; else it is only in
 * the list. Optional reminder mail "… Tage vorher" to the members of the
 * linked groups/courses (Cron\EventJob).
 */
final class EventsTab extends ConfigTab
{
    private const NS = 'xsa_event';
    private const PARAM = 'xsa_event_id';
    private const PAST = 'xsa_event_past';

    public function getId(): string
    {
        return 'events';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    /** Who sees the tab and adds appointments: who may use the tabs, and every teacher of the Kollegium with "write". */
    public static function mayEnter(int $refId, int $objId, int $userId): bool
    {
        global $DIC;
        return SchoolAccess::mayAdminister($refId, $userId)
            || (Staff::isTeacher($objId, $userId)
                && $DIC->access()->checkAccessOfUser($userId, 'write', '', $refId));
    }

    /** Class teachers and the school management (while the Kollegium is empty: who may use the tabs). */
    public static function mayManage(int $refId, int $objId, int $userId): bool
    {
        return SchoolAccess::mayAdminister($refId, $userId)
            && (Staff::isLead($objId, $refId, $userId) || !Staff::isSetUp($objId));
    }

    public function execute(string $action): string
    {
        if (!self::mayEnter($this->refId(), $this->objId(), $this->userId())) {
            $this->failure($this->lng('permission_denied'), true);
            $this->ctrl->redirectByClass(\ilObjSchoolAdministrationGUI::class, 'showContent');
        }
        return match ($action) {
            'add' => $this->eventForm(null)->getHTML(),
            'create' => $this->save(null),
            'edit' => $this->eventForm($this->changeable())->getHTML(),
            'update' => $this->save($this->changeable()),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function repo(): EventRepository
    {
        return new EventRepository($this->dic->database());
    }

    private function calendar(): EventCalendar
    {
        return new EventCalendar($this->dic->database(), $this->repo());
    }

    private function objId(): int
    {
        return $this->gui->getSchoolObjId();
    }

    private function refId(): int
    {
        return $this->gui->getSchoolRefId();
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    private function mayChange(Event $event): bool
    {
        return $event->createdBy === $this->userId() || self::mayManage($this->refId(), $this->objId(), $this->userId());
    }

    /** The requested appointment, if this person may change it. */
    private function changeable(): Event
    {
        $id = ListTable::getRequestedId(self::NS);
        $event = $this->repo()->get($id > 0 ? $id : $this->queryInt(self::PARAM), $this->objId());
        if ($event === null) {
            $this->redirect('show');
        }
        if (!$this->mayChange($event)) {
            $this->failure($this->txt('ev_not_yours'), true);
            $this->redirect('show');
        }
        return $event;
    }

    private function name(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
        return $name !== '' ? $name : $this->txt('poll_unknown_person');
    }

    private function targetTitle(string $target): string
    {
        if ($target === EventCalendar::SCHOOL) {
            return $this->txt('ev_school_calendar');
        }
        $refId = EventCalendar::refOf($target);
        $title = \ilObject::_exists($refId, true) ? (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) : '';
        return $title !== '' ? $title : $this->txt('ev_group_gone');
    }

    // ---------------------------------------------------------------------
    // List
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $past = $this->queryInt(self::PAST) === 1;
        $html = Intro::html($this->plugin, 'ev_info');
        $add = $this->ui->button()->primary($this->txt('ev_add'), $this->link('add'));
        $today = date('Y-m-d');
        $all = $this->repo()->byObject($this->objId());
        $events = array_values(array_filter($all, static fn(Event $e): bool => $e->isPast($today) === $past));
        if ($past) {
            $events = array_reverse($events);
        }
        $hasPast = count(array_filter($all, static fn(Event $e): bool => $e->isPast($today))) > 0;
        $this->ctrl->setParameter($this->gui, self::PAST, $past ? 0 : 1);
        $toggle = $this->ui->button()->standard($this->txt($past ? 'ev_show_coming' : 'ev_show_past'), $this->link('show'));
        $this->ctrl->setParameter($this->gui, self::PAST, null);
        if ($events === []) {
            $box = $this->ui->messageBox()->info($this->txt($past ? 'ev_none_past' : 'ev_none'));
            $buttons = $past ? [$toggle] : ($hasPast ? [$add, $toggle] : [$add]);
            return $html . $this->render($box->withButtons($buttons));
        }
        $toolbar = $this->dic->toolbar();
        if (!$past) {
            $toolbar->addComponent($add);
        }
        if ($past || $hasPast) {
            $toolbar->addComponent($toggle);
        }
        $records = [];
        foreach ($events as $i => $event) {
            $where = [$this->txt('ev_list_only')];
            foreach ($this->repo()->targets($event->id) as $target => $calId) {
                if ($calId > 0) {
                    $where[] = $this->targetTitle($target);
                }
            }
            $remind = '–';
            if ($event->remindDays > 0 && ($event->reminded || $this->reminderGroups(array_map('strval', array_keys($this->repo()->targets($event->id)))) !== [])) {
                $remind = $event->reminded ? $this->txt('ev_reminded') : sprintf($this->txt('ev_remind_short'), $event->remindDays);
            }
            $records[] = [
                'id' => (string) $event->id,
                'data' => [
                    'date' => ListTable::text(\ilDatePresentation::formatPeriod($event->startDate(), $event->endDate())),
                    'title' => ListTable::text($event->title) . ($event->description !== '' ? '<br><small>' . ListTable::multiline($event->description) . '</small>' : ''),
                    'location' => ListTable::text($event->location),
                    'where' => ListTable::text(implode(', ', $where)),
                    'remind' => ListTable::text($remind),
                    'by' => ListTable::text($this->name($event->createdBy)),
                ],
                'sort' => ['date' => sprintf('%05d', $i)],
                'disabled' => $this->mayChange($event) ? [] : ['edit', 'delete'],
            ];
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_events', $this->txt($past ? 'ev_past' : 'mng_sub_events'), [
            'date' => $column->text($this->txt('ev_date')),
            'title' => $column->text($this->txt('ev_title')),
            'location' => $column->text($this->txt('ev_location')),
            'where' => $column->text($this->txt('ev_where')),
            'remind' => $column->text($this->txt('ev_remind_col')),
            'by' => $column->text($this->txt('ev_by')),
        ], $records, 100))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS);
        return $html . $table->render();
    }

    // ---------------------------------------------------------------------
    // Add, change, delete
    // ---------------------------------------------------------------------

    /**
     * The calendars offered: the linked groups/courses and the school
     * calendar; those this person may not write into are greyed out.
     *
     * @return array<string, array{title: string, allowed: bool, hint: string}>
     */
    private function offeredTargets(?Event $event): array
    {
        $me = $this->userId();
        $offered = [];
        $hasSchool = EventCalendar::schoolCategory() > 0;
        $schoolRef = $hasSchool ? EventCalendar::schoolRef() : 0;
        $existing = $event !== null ? $this->repo()->targets($event->id) : [];
        // the group of the school calendar is offered once, as "Schulkalender"
        $groups = array_filter($this->repo()->groups($this->objId()), static fn(int $r): bool => $schoolRef === 0 || $r !== $schoolRef);
        $targets = array_map(static fn(int $r): string => EventCalendar::groupTarget($r), array_values($groups));
        // already in that group as a linked group: not a second time as school calendar
        if ($hasSchool && ($schoolRef === 0 || !isset($existing[EventCalendar::groupTarget($schoolRef)]) || isset($existing[EventCalendar::SCHOOL]))) {
            $targets[] = EventCalendar::SCHOOL;
        }
        // calendars the appointment is in already stay visible
        foreach (array_keys($existing) as $target) {
            if (!in_array($target, $targets, true)) {
                $targets[] = $target;
            }
        }
        foreach ($targets as $target) {
            $allowed = EventCalendar::mayWrite($me, $target);
            $hint = '';
            if (!$allowed) {
                $off = $target === EventCalendar::SCHOOL
                    ? EventCalendar::schoolCategory() === 0
                    : EventCalendar::groupCategory(EventCalendar::refOf($target)) === 0;
                $hint = $this->txt($off ? 'ev_target_off' : 'ev_target_no_right');
            }
            $offered[$target] = ['title' => $this->targetTitle($target), 'allowed' => $allowed, 'hint' => $hint];
        }
        return $offered;
    }

    private function eventForm(?Event $event): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        if ($event !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $event->id);
        }
        $form->setFormAction($this->formAction($event === null ? 'create' : 'update'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $form->setTitle($this->txt($event === null ? 'ev_add' : 'ev_edit'));
        $form->setDescription($this->txt('ev_form_info'));

        $title = new \ilTextInputGUI($this->txt('ev_title'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(128);
        $title->setValue($event?->title ?? '');
        $form->addItem($title);

        // like the core appointment form
        $period = new \ilDateDurationInputGUI($this->txt('ev_date'), 'period');
        $period->setRequired(true);
        $period->enableToggleFullTime($this->lng('cal_fullday_title'), $event?->fullday ?? true);
        $period->setShowTime(true);
        $period->setMinuteStepSize(5);
        $tomorrow = new \ilDate(date('Y-m-d', strtotime('+1 day')), IL_CAL_DATE);
        $period->setStart($event?->startDate() ?? $tomorrow);
        $period->setEnd($event?->endDate() ?? $tomorrow);
        $period->setInfo($this->txt('ev_date_info'));
        $form->addItem($period);

        $location = new \ilTextInputGUI($this->txt('ev_location'), 'location');
        $location->setMaxLength(128);
        $location->setValue($event?->location ?? '');
        $form->addItem($location);

        $description = new \ilTextAreaInputGUI($this->txt('ev_description'), 'description');
        $description->setRows(3);
        $description->setValue($event?->description ?? '');
        $form->addItem($description);

        $offered = $this->offeredTargets($event);
        $where = new \ilCheckboxGroupInputGUI($this->txt('ev_targets'), 'targets');
        foreach ($offered as $target => $o) {
            $mailed = $this->reminderGroups([$target]);
            $note = $o['hint'] !== '' ? $o['hint'] : ($mailed !== [] ? sprintf($this->txt('ev_members'), count(EventMailer::members($mailed))) : '');
            $option = new \ilCheckboxOption(Html::e($o['title']) . ($note !== '' ? ' (' . $note . ')' : ''), $target);
            $option->setDisabled(!$o['allowed']);
            $where->addOption($option);
        }
        // a new appointment goes into the calendar of the own group unless unticked (user decision 2026-12-27)
        $own = EventCalendar::groupTarget($this->repo()->ownGroup($this->objId()));
        $ticked = ($offered[$own]['allowed'] ?? false) ? [$own] : [];
        $where->setValue($event !== null ? array_keys($this->repo()->targets($event->id)) : $ticked);
        $info = $this->txt('ev_targets_info');
        if ($offered === []) {
            $info .= ' ' . $this->txt(EventsTab::mayManage($this->refId(), $this->objId(), $this->userId()) ? 'ev_targets_none_manage' : 'ev_targets_none');
        }
        if (\SchoolAdministration\Demo\Demo::isDemo($this->objId())) {
            $info .= ' ' . $this->txt('ev_demo_no_calendar');
        }
        $where->setInfo($info);
        $form->addItem($where);

        $preset = $this->repo()->remindPreset($this->objId());
        $remind = new \ilCheckboxInputGUI($this->txt('ev_remind'), 'remind');
        // preset only if somebody would get it
        $remind->setChecked($event !== null ? $event->remindDays > 0 : $preset > 0 && $this->reminderGroups($ticked) !== []);
        $remind->setInfo($this->txt('ev_remind_info'));
        $days = new \ilNumberInputGUI($this->txt('ev_remind_days'), 'remind_days');
        $days->setMinValue(1);
        $days->setMaxValue(60);
        $days->setSize(3);
        $days->setRequired(true);
        $days->setSuffix($this->txt('poll_days_before'));
        $days->setValue((string) ($event !== null && $event->remindDays > 0 ? $event->remindDays : max(1, $preset > 0 ? $preset : 3)));
        $remind->addSubItem($days);
        $form->addItem($remind);

        $form->addCommandButton($this->cmd($event === null ? 'create' : 'update'), $this->lng('save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /**
     * @param list<string> $targets ticked calendars
     * @return list<int> groups/courses whose members get the reminder
     */
    private function reminderGroups(array $targets): array
    {
        return EventMailer::reminderGroups($targets, $this->repo()->groups($this->objId()), EventCalendar::schoolRef());
    }

    private function save(?Event $event): string
    {
        $form = $this->eventForm($event);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        /** @var \ilDateDurationInputGUI $period */
        $period = $form->getItemByPostVar('period');
        $start = $period->getStart();
        $end = $period->getEnd();
        if (!$start instanceof \ilDateTime || !$end instanceof \ilDateTime) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        // ticked calendars this person may write into; greyed out ones keep what they had
        $raw = $form->getInput('targets');
        $ticked = array_map('strval', is_array($raw) ? $raw : []);
        $wanted = [];
        foreach ($this->offeredTargets($event) as $target => $o) {
            $had = $event !== null && array_key_exists($target, $this->repo()->targets($event->id));
            if ($o['allowed'] ? in_array($target, $ticked, true) : $had) {
                $wanted[] = $target;
            }
        }
        $remind = (bool) $form->getInput('remind');
        if ($remind && $this->reminderGroups($wanted) === []) {
            $this->failure($this->txt('ev_remind_no_group'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $id = $this->repo()->save($event, $this->objId(), [
            'title' => trim((string) $form->getInput('title')),
            'location' => trim((string) $form->getInput('location')),
            'description' => trim((string) $form->getInput('description')),
            'fullday' => $start instanceof \ilDate,
            'start' => (int) $start->get(IL_CAL_UNIX),
            'end' => (int) $end->get(IL_CAL_UNIX),
            'remind_days' => $remind ? max(1, (int) $form->getInput('remind_days')) : 0,
        ], $this->userId());

        $saved = $this->repo()->get($id, $this->objId());
        if ($saved !== null) {
            $this->calendar()->sync($saved, $wanted, $this->userId());
        }
        $this->success($event === null ? 'ev_created' : 'ev_saved');
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $event = $this->changeable();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt($this->repo()->targets($event->id) !== [] ? 'ev_delete_confirm_cal' : 'ev_delete_confirm'));
        $confirm->addItem(self::PARAM, (string) $event->id, \ilDatePresentation::formatPeriod($event->startDate(), $event->endDate()) . ': ' . Html::e($event->title));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): never
    {
        // the confirmation posts "xsa_event_id[]"
        $body = $this->dic->http()->request()->getParsedBody();
        $raw = is_array($body) ? ($body[self::PARAM] ?? null) : null;
        $id = (int) (is_array($raw) ? ($raw[0] ?? 0) : ($raw ?? 0));
        $event = $this->repo()->get($id, $this->objId());
        if ($event !== null && $this->mayChange($event)) {
            $this->calendar()->deleteEvent($event);
            $this->success('ev_deleted');
        }
        $this->redirect('show');
    }
}
