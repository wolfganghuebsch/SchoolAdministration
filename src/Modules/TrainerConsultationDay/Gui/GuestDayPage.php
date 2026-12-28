<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Calendar\CalendarSync;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\ClassBookings;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\Recipients\TraineeFilter;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\Gui\EventsTab;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * A consultation day of another class, shown in the class that was asked
 * or takes part (user decision 2026-12-26). Its class teachers agree or
 * decline here; its teachers see date, teams and the appointments of their
 * OWN students, never those of the other classes, and change nothing.
 */
final class GuestDayPage
{
    public const COMMANDS = ['guestDay', 'guestAccept', 'guestDecline', 'guestConfirmLeave', 'guestLeave'];
    /** Commands that change something: only with the token of ilCtrl. */
    public const UNSAFE = ['guestAccept', 'guestDecline', 'guestLeave'];
    public const PARAM_DAY = 'xsa_day';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private DayClasses $classes;

    public function __construct(
        private readonly \ilObjSchoolAdministrationGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->classes = new DayClasses($DIC->database());
    }

    /** Link to the page of a day inside the class $gui shows. */
    public static function link(\ilObjSchoolAdministrationGUI $gui, int $entryId, string $command = 'guestDay'): string
    {
        global $DIC;
        $DIC->ctrl()->setParameter($gui, self::PARAM_DAY, $entryId);
        $link = $DIC->ctrl()->getLinkTarget($gui, $command);
        $DIC->ctrl()->setParameter($gui, self::PARAM_DAY, null);
        return $link;
    }

    /** The caller checked that the person is a teacher of this class. */
    public function execute(string $command): string
    {
        [$entry, $state] = $this->day();
        Audience::enter(Audience::ofEntry($this->dic->database(), $entry->id));
        if ($command !== 'guestDay') {
            if (!$this->mayAnswer()) {
                $this->back('failure', $this->dic->language()->txt('permission_denied'), $entry->id);
            }
            if (DayLock::lockedQuietly($entry->id)) {
                $this->back('failure', $this->txt('tcd_guest_locked'), $entry->id);
            }
        }
        return match (true) {
            $command === 'guestAccept' && $state === DayClasses::ASKED => $this->answer($entry, DayClasses::ACCEPTED),
            $command === 'guestDecline' && $state === DayClasses::ASKED,
            $command === 'guestLeave' && $state === DayClasses::ACCEPTED => $this->answer($entry, DayClasses::DECLINED),
            $command === 'guestConfirmLeave' && $state === DayClasses::ACCEPTED => $this->confirmLeave($entry),
            default => $this->show($entry, $state),
        };
    }

    /** @return array{0: Entry, 1: string} the day of the request; leaves the page if this class was never asked, declined or was taken out */
    private function day(): array
    {
        $query = $this->dic->http()->wrapper()->query();
        $id = $query->has(self::PARAM_DAY) ? $query->retrieve(self::PARAM_DAY, $this->dic->refinery()->kindlyTo()->int()) : 0;
        foreach ($this->classes->daysOf($this->objId()) as $day) {
            if ($day['entry']->id === $id) {
                return [$day['entry'], $day['state']];
            }
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->txt('tcd_guest_gone'), true);
        $this->dic->ctrl()->redirect($this->gui, 'showOverview');
        exit;
    }

    private function mayAnswer(): bool
    {
        return EventsTab::mayManage($this->gui->getModuleRefId(), $this->objId(), (int) $this->dic->user()->getId());
    }

    /** @param DayClasses::ACCEPTED|DayClasses::DECLINED $state */
    private function answer(Entry $entry, string $state): never
    {
        $db = $this->dic->database();
        $this->classes->answer($entry->id, $this->objId(), $state, (int) $this->dic->user()->getId());
        // the day has (or loses) the students at once, not only when its class opens it
        (new SchoolSource($db))->sync($entry, $this->txt('tcd_school_source'));
        CalendarSync::afterRequest($this->objId());
        if ($state === DayClasses::ACCEPTED) {
            $this->back('success', $this->txt('tcd_guest_accepted'), $entry->id);
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('tcd_guest_declined'), true);
        $this->dic->ctrl()->redirect($this->gui, 'showOverview');
        exit;
    }

    private function confirmLeave(Entry $entry): string
    {
        $this->dic->ctrl()->setParameter($this->gui, self::PARAM_DAY, $entry->id);
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'guestLeave'));
        $confirm->setHeaderText($this->txt('tcd_guest_leave_ask'));
        $confirm->setConfirm($this->txt('tcd_guest_leave_do'), 'guestLeave');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'guestDay');
        return $confirm->getHTML();
    }

    // ---------------------------------------------------------------------
    // Page
    // ---------------------------------------------------------------------

    private function show(Entry $entry, string $state): string
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        return $state === DayClasses::ASKED
            ? $this->request($entry) . $this->facts($entry)
            : $this->facts($entry) . $this->gaps($entry) . $this->bookings($entry) . $this->leaveButton($entry);
    }

    private function request(Entry $entry): string
    {
        $host = \ilObjSchoolAdministration::lookupClassTitle($entry->objId);
        if (DayLock::lockedQuietly($entry->id)) {
            return $this->render($this->ui->messageBox()->info($this->txt('tcd_guest_locked')));
        }
        $asked = $this->classes->get($entry->id, $this->objId());
        $n = \ilObjUser::_lookupName($asked['asked_by'] ?? 0);
        $box = $this->ui->messageBox()->confirmation($this->e(sprintf(
            $this->txt('tcd_guest_ask'),
            trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? '')),
            $host,
            \ilObjSchoolAdministration::lookupClassTitle($this->objId())
        )));
        if (!$this->mayAnswer()) {
            return $this->render($this->ui->messageBox()->info($this->txt('tcd_guest_wait')));
        }
        return $this->render($box->withButtons([
            $this->ui->button()->standard($this->txt('tcd_guest_accept'), self::link($this->gui, $entry->id, 'guestAccept')),
            $this->ui->button()->standard($this->txt('tcd_guest_decline'), self::link($this->gui, $entry->id, 'guestDecline')),
        ])) . Intro::html($this->plugin, 'tcd_guest_ask_info');
    }

    /** Date, time, who organises it, teams with room and teachers. */
    private function facts(Entry $entry): string
    {
        $db = $this->dic->database();
        $s = (new DaySettingsRepository($db))->get($entry->id);
        $text = new TeamText($this->plugin);
        $teams = [];
        foreach (TeamText::numbered((new TeamRepository($db))->getByEntry($entry->id)) as $number => $team) {
            $teams[] = $this->e(implode(' · ', array_filter([$text->shortLabel($team, $number), trim($team->room), implode(', ', $text->teachers($team))], 'strlen')));
        }
        return $this->render($this->ui->panel()->standard($this->e($entry->title), $this->ui->listing()->descriptive([
            $this->txt('event_date') => $entry->eventDate !== null
                ? $this->e(\ilDatePresentation::formatDate(new \ilDate($entry->eventDate, IL_CAL_DATE)))
                : $this->e($this->txt('view_no_date')),
            $this->txt('view_time') => $this->e($s->start . ' – ' . $s->end),
            $this->txt('tcd_guest_host') => $this->e(\ilObjSchoolAdministration::lookupClassTitle($entry->objId)),
            $this->txt('tcd_set_teams') => $teams === [] ? '–' : implode('<br>', $teams),
        ])));
    }

    /** What is missing for the invitations: only this class can correct it. */
    private function gaps(Entry $entry): string
    {
        if (!$this->mayAnswer() || DayLock::lockedQuietly($entry->id)) {
            return '';
        }
        $db = $this->dic->database();
        $s = (new DaySettingsRepository($db))->get($entry->id);
        $count = DayClasses::incomplete((new ClassData($db, $this->objId()))->students(), $s->inviteBy, $s->audience, SchoolSource::dayOf($entry));
        return $count === 0 ? '' : $this->render($this->ui->messageBox()->info(sprintf($this->txt('tcd_guest_gaps'), $count))->withButtons([
            $this->ui->button()->standard($this->txt('mng_sub_gaps'), $this->dic->ctrl()->getLinkTargetByClass(\ilSchoolAdministrationManageGUI::class, 'gaps_show')),
        ]));
    }

    private function bookings(Entry $entry): string
    {
        $db = $this->dic->database();
        $sources = new SourceRepository($db);
        $rows = ClassBookings::rows(
            (new RecipientGrouper())->group($sources->getTrainees($entry->id), $sources->getGroupColumn($entry->id)),
            (new SchoolSource($db))->rowKeys($this->objId()),
            $this->appointments($entry)
        );
        $column = $this->ui->table()->column();
        $records = [];
        foreach ($rows as $no => $row) {
            $records[] = [
                'id' => (string) $no,
                'data' => [
                    'name' => ListTable::text($row['name']),
                    'company' => ListTable::text($row['company']),
                    'trainer' => ListTable::text($row['trainer']),
                    'appointment' => $row['appointments'] === []
                        ? ListTable::text($this->txt('tcd_guest_not_booked'))
                        : ListTable::multiline(implode("\n", $row['appointments'])),
                ],
                'sort' => ['name' => $row['name'], 'company' => $row['company'], 'trainer' => $row['trainer'], 'appointment' => $row['appointments'][0] ?? ''],
            ];
        }
        $columns = [
            'name' => $column->text($this->txt('view_trainee')),
            'company' => $column->text($this->txt('tcd_field_company')),
            'trainer' => $column->text($this->txt('staff_trainer')),
            'appointment' => $column->text($this->txt('tcd_guest_appointment')),
        ];
        if (Audience::textsForParents()) {
            // parents have no contact person
            unset($columns['trainer']);
        }
        return (new ListTable('xsa_tcd_guest', sprintf($this->txt('tcd_guest_students'), \ilObjSchoolAdministration::lookupClassTitle($this->objId())), $columns, $records, 200))->render();
    }

    /** @return array<string, list<string>> e-mail of the account and "#<key of its invitation>" => "13:30–14:00 · Team 1 · Raum 104" */
    private function appointments(Entry $entry): array
    {
        $db = $this->dic->database();
        $setup = (new BookingSetupRepository($db))->get($entry->id);
        $teams = [];
        $text = new TeamText($this->plugin);
        foreach (TeamText::numbered((new TeamRepository($db))->getByEntry($entry->id)) as $number => $team) {
            $teams[$team->id] = implode(' · ', array_filter([$text->shortLabel($team, $number), trim($team->room)], 'strlen'));
        }
        $slots = [];
        foreach ((new SlotObjectRepository($db))->byEntry($entry->id) as $slot) {
            $slots[$slot->objectId] = $slot;
        }
        $accounts = array_flip((new AccountRepository($db))->accountsByKey($entry->id));
        $result = [];
        foreach (BookingPool::get($setup->poolRefId)?->getReservations() ?? [] as $r) {
            $slot = $slots[$r['object_id']] ?? null;
            $key = TraineeFilter::key((string) \ilObjUser::_lookupEmail($r['user_id']));
            foreach ([$key, isset($accounts[$r['user_id']]) ? '#' . $accounts[$r['user_id']] : ''] as $of) {
                if ($slot !== null && $of !== '') {
                    $result[$of][] = $slot->from . '–' . $slot->to . ' · ' . ($teams[$slot->teamId] ?? '');
                }
            }
        }
        return array_map(static function (array $texts): array {
            sort($texts);
            return $texts;
        }, $result);
    }

    private function leaveButton(Entry $entry): string
    {
        return !$this->mayAnswer() || DayLock::lockedQuietly($entry->id) ? '' : '<p>' . $this->render(
            $this->ui->button()->standard($this->txt('tcd_guest_leave'), self::link($this->gui, $entry->id, 'guestConfirmLeave'))
        ) . '</p>';
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function back(string $type, string $text, int $entryId): never
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
        $this->dic->ctrl()->setParameter($this->gui, self::PARAM_DAY, $entryId);
        $this->dic->ctrl()->redirect($this->gui, 'guestDay');
        exit;
    }

    private function objId(): int
    {
        return $this->gui->getModuleObjId();
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
