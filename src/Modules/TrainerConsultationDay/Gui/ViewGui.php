<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Hub\ClassGroups\ClassGroupRepository;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookedBy;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObject;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\TrainerBooking;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\BookingNotifier;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\Recipients\Trainee;
use SchoolAdministration\Recipients\TraineeFilter;
use SchoolAdministration\UI\ListTable;

/**
 * The one view of a consultation day for everyone, like the content of
 * an ILIAS course: header, "Your appointments", "Book appointments"
 * (booking into the native booking pool, which trainers cannot see) and
 * "My trainees". Teachers and administrators get the tab "Overview".
 * "Write" only adds the button "Manage" (added by the entry GUI).
 */
final class ViewGui
{
    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private TeamText $text;
    /** @var array<int, Team> number => team */
    private array $teams;
    /** @var array<int, BookingPool|null> team id => pool */
    private array $pools = [];
    private BookingSetup $setup;

    /** Commands of the view (read permission), see execute(). */
    public const COMMANDS = [
        'bookSlot', 'confirmBookSlot', 'cancelBooking', 'confirmCancelBooking', 'filterTeams', 'setLayout',
        ...StaffOverviewGui::COMMANDS,
    ];
    private const PARAM_TEAM = 'xsa_team';
    private const PARAM_LAYOUT = 'xsa_layout';
    /** Session keys (per entry): selected teams of the filter, chosen layout. */
    private const SESSION_TEAMS = 'xsa_tcd_teams';
    private const SESSION_LAYOUT = 'xsa_tcd_layout';
    /** Trainer preview: "booked" appointment objects, only in the session (per entry). */
    private const SESSION_PREVIEW = 'xsa_tcd_preview_bookings';
    public const LAYOUT_TABLE = 'table';
    public const LAYOUT_LIST = 'list';
    /** More teams than this: the list by time is the default (phones cannot be detected on the server). */
    public const LIST_FROM_TEAMS = 4;
    private const ANCHOR_BOOK = 'xsa_book';
    private const PARAM_OBJ = 'xsa_obj';
    private const PARAM_RSV = 'xsa_rsv';
    /** Tab of the view: "book" (default) or "overview" (teachers and administrators). */

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->text = new TeamText($plugin);
        $this->teams = TeamText::numbered((new TeamRepository($DIC->database()))->getByEntry($gui->getEntry()->id));
        $setup = (new BookingSetupRepository($DIC->database()))->get($gui->getEntry()->id);
        $this->setup = $setup;
        $slotObjects = (new SlotObjectRepository($DIC->database()))->byEntry($gui->getEntry()->id);
        foreach ($this->teams as $team) {
            $this->pools[$team->id] = BookingSetupService::poolOfTeam($team, $setup, $slotObjects);
        }
    }

    /**
     * The view depends on the role (ILIAS RBAC and the teams of the day):
     * - managers ("write"): "Overview" of all teams (key figures, grid,
     *   export, door signs),
     * - teachers (team member, group admin/tutor): "Overview" of their
     *   own team(s),
     * - trainers (everyone else with "read"): "Your appointments", "Book
     *   appointments", "My trainees".
     * Staff see the trainer view only through the trainer preview.
     */
    public function render(): string
    {
        // finger-friendly buttons, striped rows, framed "Your appointments" (only what the UI framework lacks)
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/booking.css');
        if ($this->isStaff()) {
            $staff = $this->staff();
            return $this->header() . '<div class="xsa-booking">'
                . ($this->gui->mayWrite() ? $staff->renderManager() : $staff->renderTeacher((int) $this->dic->user()->getId()))
                . '</div>';
        }
        return $this->header()
            . '<div class="xsa-booking"><div class="xsa-mine">' . $this->myBookings() . '</div>'
            . $this->timetable() . '</div>'
            . $this->myTrainees();
    }

    /** Overview for the management (key figures, without booking, plan, export, door signs): step "5. Bookings". */
    public function renderManagerOverview(): string
    {
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/booking.css');
        return '<div class="xsa-booking">' . $this->staff()->renderManager() . '</div>';
    }

    private function staff(): StaffOverviewGui
    {
        return new StaffOverviewGui($this->gui, $this->plugin, $this->teams, $this->setup, $this->booking());
    }

    private function header(): string
    {
        $entry = $this->gui->getEntry();
        $s = (new DaySettingsRepository($this->dic->database()))->get($entry->id);
        $rooms = array_unique(array_filter(array_map(static fn(Team $t) => trim($t->room), $this->teams), 'strlen'));
        $items = [
            $this->txt('event_date') => $entry->eventDate !== null
                ? \ilDatePresentation::formatDate(new \ilDate($entry->eventDate, IL_CAL_DATE))
                : $this->txt('view_no_date'),
            $this->txt('view_time') => $s->start . ' – ' . $s->end,
            $this->txt('view_rooms') => $rooms === [] ? '–' : implode(', ', $rooms),
        ];
        $items = array_map(fn(string $v) => $this->e($v), $items);
        $content = [$this->ui->listing()->descriptive($items)];
        if ($entry->description !== '') {
            $content[] = $this->ui->legacy('<p>' . nl2br($this->e($entry->description)) . '</p>');
        }
        return $this->render2($this->ui->panel()->standard($this->e($entry->title), $content));
    }

    // ---------------------------------------------------------------------
    // My trainees
    // ---------------------------------------------------------------------

    private function myTrainees(): string
    {
        $trainees = $this->getMyTrainees();
        if ($trainees === []) {
            $content = $this->ui->messageBox()->info($this->txt('view_my_trainees_none'));
            return $this->render2($this->ui->panel()->standard($this->txt('tcd_tab_my_trainees'), $content));
        }
        $records = [];
        foreach ($trainees as $no => $t) {
            $name = trim($t->get(F::TRAINEE_LAST_NAME->value) . ', ' . $t->get(F::TRAINEE_FIRST_NAME->value), ', ');
            $records[] = [
                'id' => (string) $no,
                'data' => [
                    'name' => ListTable::text($name),
                    'class' => ListTable::text($t->get(F::TRAINEE_CLASS->value)),
                    'company' => ListTable::text($t->get(F::COMPANY->value)),
                ],
                'sort' => [
                    'name' => $name,
                    'class' => $t->get(F::TRAINEE_CLASS->value),
                    'company' => $t->get(F::COMPANY->value),
                ],
            ];
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_tcd_my_trainees', $this->txt('tcd_tab_my_trainees'), [
            'name' => $column->text($this->txt('view_trainee')),
            'class' => $column->text($this->txt('view_class')),
            'company' => $column->text($this->txt('tcd_field_company')),
        ], $records);
        return '<p>' . $this->e($this->txt('view_my_trainees_info')) . '</p>' . $table->render();
    }

    /**
     * Trainees of the current user: as trainer (e-mail in the imported
     * data) or as admin/tutor of a class group of the entry.
     *
     * @return list<Trainee>
     */
    private function getMyTrainees(): array
    {
        $user = $this->dic->user();
        $entryId = $this->gui->getEntry()->id;
        $classes = [];
        foreach ((new ClassGroupRepository($this->dic->database()))->getByEntry($entryId) as $refId => $className) {
            if (\ilObject::_lookupType($refId, true) !== 'grp' || \ilObject::_isInTrash($refId)) {
                continue;
            }
            $members = \ilGroupParticipants::_getInstanceByObjId(\ilObject::_lookupObjId($refId));
            if ($members->isAdmin($user->getId()) || $members->isTutor($user->getId())) {
                $classes[] = $className;
            }
        }
        $sources = new SourceRepository($this->dic->database());
        $trainees = $sources->getTrainees($entryId);
        $group = $sources->getGroupColumn($entryId);
        $mine = TraineeFilter::forUser($trainees, (string) $user->getEmail(), $classes, $group);
        if ($mine === []) {
            // invited without an e-mail address in the data (parents, by letter): the account knows
            $recipients = (new RecipientGrouper())->group($trainees, $group);
            $mine = BookedBy::ofEntry($this->dic->database(), $entryId, $recipients)->recipient($user->getId(), (string) $user->getEmail())?->getTrainees() ?? [];
        }
        return $mine;
    }

    // ---------------------------------------------------------------------
    // Book appointments ("Termine buchen")
    // ---------------------------------------------------------------------

    /**
     * "Book appointments": team filter (toggle buttons, kept in the
     * session), switch "Table | List" and either
     * - the timetable (UI Data Table): rows = times, columns = teams, or
     * - the list by time: one block per time with one large button per
     *   FREE team; own bookings marked, teams booked by others not shown.
     * Default: list when more than 3 teams are shown (no JS to detect
     * phones). Cells of the table: free -> "Book" (short confirmation,
     * interruptive modal); booked by me -> "Booked ✓" + "Cancel"; booked
     * by others -> "taken" (no names); started -> "–".
     */
    private function timetable(): string
    {
        $title = $this->txt('view_book_title');
        if ($this->teams === []) {
            return $this->render2($this->ui->panel()->standard($title, $this->ui->messageBox()->info($this->txt('view_teams_none'))));
        }
        $booking = $this->booking();
        if ($booking === null) {
            return $this->legacyPools($title);
        }
        $userId = (int) $this->dic->user()->getId();
        // trainer preview: like a trainer who may book; bookings only in the session
        $preview = $this->gui->isPreview();
        $mayBook = $preview || $booking->mayBook($userId);
        $limit = $mayBook && ($preview ? $this->previewLimitReached($booking) : $booking->limitReached($userId));
        $shown = $this->shownTeams();
        $layout = $this->layout(count($shown));

        $html = '<p>' . $this->e($this->txt($layout === self::LAYOUT_LIST ? 'view_book_info_list' : 'view_book_info')) . '</p>';
        if (!$mayBook) {
            $html .= $this->render2($this->ui->messageBox()->info($this->txt('view_book_no_access')));
        }
        if ($limit) {
            $html .= $this->render2($this->ui->messageBox()->info($this->txt('view_book_limit')));
        }
        $html .= $this->teamFilter() . $this->layoutSwitch($layout);

        // who booked which appointment object (read live from the pool)
        $bookedBy = [];
        $reservationOf = [];
        foreach (BookingPool::get($this->setup->poolRefId)?->getReservations() ?? [] as $r) {
            $bookedBy[$r['object_id']] = $r['user_id'];
            // a reservation of the current user is always "own" (also in the trainer preview)
            if ($r['user_id'] === $userId) {
                $reservationOf[$r['object_id']] = $r['id'];
            }
        }
        if ($preview) {
            foreach ($this->previewBookings() as $objectId) {
                if (!isset($bookedBy[$objectId])) {
                    $bookedBy[$objectId] = $userId;
                    $reservationOf[$objectId] = -$objectId;
                }
            }
        }
        /** @var array<string, array{to: string, cells: array<int, SlotObject>}> $rows start => team id => object */
        $rows = [];
        $teamIds = array_map(static fn(Team $t) => $t->id, $this->teams);
        foreach ($booking->objects() as $slot) {
            if (!in_array($slot->teamId, $teamIds, true)) {
                continue;
            }
            $rows[$slot->from]['to'] = $slot->to;
            $rows[$slot->from]['cells'][$slot->teamId] = $slot;
        }
        ksort($rows);
        $state = [
            'rows' => $rows,
            'bookedBy' => $bookedBy,
            'own' => $reservationOf,
            'ownTimes' => $this->ownTimes($booking, $userId),
            'date' => (string) $this->gui->getEntry()->eventDate,
            'canBook' => $mayBook && !$limit,
        ];
        $modals = [];
        $html .= $layout === self::LAYOUT_LIST
            ? $this->timeList($shown, $state, $modals)
            : $this->grid($shown, $state, $modals);
        // anchor: after using the filter the page opens here again, not at the top
        return '<div id="' . self::ANCHOR_BOOK . '"></div>'
            . $this->render2($this->ui->panel()->standard($title, $this->ui->legacy($html))) . $this->render2($modals);
    }

    /**
     * @param array<int, Team> $shown number => team
     * @param array<string, mixed> $state see timetable()
     * @param list<\ILIAS\UI\Component\Modal\Interruptive> $modals
     */
    private function grid(array $shown, array $state, array &$modals): string
    {
        // a plain semantic table (plugin template): the UI Data Table always brings
        // view controls, sorting and column resizing, which a timetable does not need
        $tpl = $this->plugin->getTemplate('tpl.timetable.html', true, true);
        $tpl->setVariable('CAPTION', $this->e($this->txt('view_book_table')));
        $tpl->setVariable('TIME_TITLE', $this->e($this->txt('view_col_time')));
        foreach ($shown as $number => $team) {
            [$line, $full] = $this->teamLine($team);
            if ($line !== '') {
                $tpl->setCurrentBlock('head_line');
                $tpl->setVariable('LINE', $this->e($line));
                $tpl->setVariable('FULL', $this->e($full));
                $tpl->parseCurrentBlock();
            }
            $tpl->setCurrentBlock('head');
            $tpl->setVariable('TEAM', $this->e($this->text->shortLabel($team, $number)));
            $tpl->setVariable('COLOR', (string) (($number - 1) % 6));
            $tpl->parseCurrentBlock();
        }
        $conflict = false;
        foreach ($state['rows'] as $from => $row) {
            $cells = '';
            foreach ($shown as $number => $team) {
                $slot = $row['cells'][$team->id] ?? null;
                $cells .= $slot === null ? '<td class="xsa-none">–</td>' : $this->cell(
                    $slot, $team, $number, $state['bookedBy'][$slot->objectId] ?? 0, $state['own'][$slot->objectId] ?? 0,
                    $state['date'], $state['canBook'], $state['ownTimes'][$slot->from] ?? '', $modals, $conflict
                );
            }
            $tpl->setCurrentBlock('row');
            // the row of an own appointment is highlighted
            $tpl->setVariable('ROW_CLASS', isset($state['ownTimes'][$from]) ? 'xsa-row-own' : '');
            $tpl->setVariable('TIME', $this->e($from . '–' . $row['to']));
            $tpl->setVariable('CELLS', $cells);
            $tpl->parseCurrentBlock();
        }
        $hint = $conflict ? '<p>' . $this->e($this->txt('view_book_own_time')) . '</p>' : '';
        return $hint . $tpl->get();
    }

    /**
     * List by time: one block per time ("14:00–14:30"), inside one large
     * button per free team "Team 1 · 102"; the own booking of that time
     * with "Cancel" instead (then no other team is offered). Started
     * times are left out (except own bookings).
     *
     * @param array<int, Team> $shown number => team
     * @param array<string, mixed> $state see timetable()
     * @param list<\ILIAS\UI\Component\Modal\Interruptive> $modals
     */
    private function timeList(array $shown, array $state, array &$modals): string
    {
        $blocks = [];
        foreach ($state['rows'] as $from => $row) {
            $parts = [];
            $own = false;
            $started = false;
            // own booking at this time (also with a team hidden by the filter)
            foreach ($this->teams as $number => $team) {
                $slot = $row['cells'][$team->id] ?? null;
                $rsv = $slot !== null ? ($state['own'][$slot->objectId] ?? 0) : 0;
                if ($rsv === 0) {
                    continue;
                }
                $own = true;
                $started = $slot->startsAt($state['date']) <= time();
                $line = $this->ownLabel($team, $number);
                if (!$started && $this->mayCancel($rsv)) {
                    $modal = $this->cancelModal($rsv, $this->appointmentText($slot->from . '–' . $slot->to, $team, $number));
                    $modals[] = $modal;
                    $line .= $this->render2($this->ui->button()->shy($this->txt('view_cancel'), '')->withOnClick($modal->getShowSignal()));
                }
                $parts[] = '<div class="xsa-own">' . $line . '</div>';
            }
            $first = reset($row['cells']);
            if (!$own && $first instanceof SlotObject && $first->startsAt($state['date']) <= time()) {
                continue;
            }
            if (!$own) {
                $buttons = [];
                $free = [];
                foreach ($shown as $number => $team) {
                    $slot = $row['cells'][$team->id] ?? null;
                    if ($slot === null || ($state['bookedBy'][$slot->objectId] ?? 0) > 0) {
                        continue;
                    }
                    $free[] = $this->teamRoom($team, $number);
                    if ($state['canBook']) {
                        $modal = $this->bookModal($team, $number, $slot->objectId, $slot);
                        $modals[] = $modal;
                        $buttons[] = $this->render2($this->bookButton($team, $number, $slot)->withOnClick($modal->getShowSignal()));
                    }
                }
                if ($free === []) {
                    $parts[] = '<div class="xsa-taken">' . $this->e($this->txt('view_list_full')) . '</div>';
                } elseif ($buttons !== []) {
                    $parts[] = '<div class="xsa-free-list">' . implode('', $buttons) . '</div>';
                } else {
                    $parts[] = '<p>' . $this->e($this->txt('view_cell_free') . ': ' . implode(', ', $free)) . '</p>';
                }
            }
            $blocks[] = $this->ui->panel()->sub($this->e($from . '–' . $row['to']), $this->ui->legacy(implode('', $parts)));
        }
        if ($blocks === []) {
            return $this->render2($this->ui->messageBox()->info($this->txt('view_book_full')));
        }
        return '<div class="xsa-timelist">' . $this->render2($blocks) . '</div>';
    }

    /** "Team 1 · 102" */
    private function teamRoom(Team $team, int $number): string
    {
        return implode(' · ', array_filter([$this->text->shortLabel($team, $number), trim($team->room)], 'strlen'));
    }

    // ---------------------------------------------------------------------
    // Team filter and layout (kept in the session, like core table settings)
    // ---------------------------------------------------------------------

    /** @return list<int> selected team ids that still exist; [] = all */
    private function selectedTeamIds(): array
    {
        $all = \ilSession::get(self::SESSION_TEAMS);
        $ids = is_array($all) ? ($all[$this->gui->getEntry()->id] ?? []) : [];
        $existing = array_map(static fn(Team $t) => $t->id, $this->teams);
        return array_values(array_intersect(array_map('intval', (array) $ids), $existing));
    }

    /** @return array<int, Team> number => team, after the filter */
    private function shownTeams(): array
    {
        $selected = $this->selectedTeamIds();
        return $selected === [] ? $this->teams : array_filter($this->teams, static fn(Team $t) => in_array($t->id, $selected, true));
    }

    private function layout(int $shownTeams): string
    {
        $all = \ilSession::get(self::SESSION_LAYOUT);
        $chosen = is_array($all) ? ($all[$this->gui->getEntry()->id] ?? '') : '';
        if (in_array($chosen, [self::LAYOUT_TABLE, self::LAYOUT_LIST], true)) {
            return $chosen;
        }
        return self::defaultLayout($shownTeams);
    }

    public static function defaultLayout(int $shownTeams): string
    {
        return $shownTeams >= self::LIST_FROM_TEAMS ? self::LAYOUT_LIST : self::LAYOUT_TABLE;
    }

    /**
     * Toggle buttons "All | Team 1 | Team 2 | …" (engaged = selected), the
     * room in a small second line; several teams can be selected.
     */
    private function teamFilter(): string
    {
        if (count($this->teams) < 2) {
            return '';
        }
        $selected = $this->selectedTeamIds();
        $buttons = [$this->ui->button()->standard($this->e($this->txt('view_filter_all')), $this->filterLink(0))
            ->withEngagedState($selected === [])];
        foreach ($this->teams as $number => $team) {
            $label = $this->e($this->text->shortLabel($team, $number))
                . (trim($team->room) !== '' ? '<br><small>' . $this->e(trim($team->room)) . '</small>' : '');
            $buttons[] = $this->ui->button()->standard($label, $this->filterLink($team->id))
                ->withEngagedState(in_array($team->id, $selected, true));
        }
        return '<p>' . $this->e($this->txt('view_filter_info')) . '</p>'
            . '<div class="xsa-chips">' . $this->render2($buttons) . '</div>';
    }

    private function filterLink(int $teamId): string
    {
        $this->ctrl()->setParameter($this->gui, self::PARAM_TEAM, $teamId);
        $link = $this->ctrl()->getLinkTarget($this->gui, 'filterTeams');
        $this->ctrl()->setParameter($this->gui, self::PARAM_TEAM, null);
        return $link;
    }

    /** "Table | List" (ViewControl Mode). */
    private function layoutSwitch(string $layout): string
    {
        $actions = [];
        foreach ([self::LAYOUT_LIST => 'view_layout_list', self::LAYOUT_TABLE => 'view_layout_table'] as $mode => $key) {
            $this->ctrl()->setParameter($this->gui, self::PARAM_LAYOUT, $mode);
            $actions[$this->txt($key)] = $this->ctrl()->getLinkTarget($this->gui, 'setLayout');
        }
        $this->ctrl()->setParameter($this->gui, self::PARAM_LAYOUT, null);
        $mode = $this->ui->viewControl()->mode($actions, $this->txt('view_layout'))
            ->withActive($this->txt($layout === self::LAYOUT_LIST ? 'view_layout_list' : 'view_layout_table'));
        return '<div class="xsa-layout">' . $this->render2($mode) . '</div>';
    }

    /** Toggles a team in the filter; 0 = all teams. */
    private function filterTeams(): string
    {
        $teamId = $this->int(self::PARAM_TEAM, false);
        $selected = $this->selectedTeamIds();
        if ($teamId <= 0) {
            $selected = [];
        } elseif (in_array($teamId, $selected, true)) {
            $selected = array_values(array_diff($selected, [$teamId]));
        } else {
            $selected[] = $teamId;
        }
        if (count($selected) >= count($this->teams)) {
            $selected = [];
        }
        $this->store(self::SESSION_TEAMS, $selected);
        return $this->backToView(self::ANCHOR_BOOK);
    }

    private function setLayout(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $layout = $query->has(self::PARAM_LAYOUT) ? $query->retrieve(self::PARAM_LAYOUT, $this->dic->refinery()->kindlyTo()->string()) : '';
        if (in_array($layout, [self::LAYOUT_TABLE, self::LAYOUT_LIST], true)) {
            $this->store(self::SESSION_LAYOUT, $layout);
        }
        return $this->backToView(self::ANCHOR_BOOK);
    }

    private function store(string $key, mixed $value): void
    {
        $all = \ilSession::get($key);
        $all = is_array($all) ? $all : [];
        $all[$this->gui->getEntry()->id] = $value;
        \ilSession::set($key, $all);
    }

    /**
     * Small line under the team name: "102 · Max Muster, Eva Beispiel",
     * and the names (tooltip).
     *
     * @return array{0: string, 1: string}
     */
    private function teamLine(Team $team): array
    {
        return [
            implode(' · ', array_filter([trim($team->room), implode(', ', TeamText::names($team))], 'strlen')),
            implode(', ', $this->text->teachers($team)),
        ];
    }

    /**
     * One cell of the timetable.
     *
     * @param list<\ILIAS\UI\Component\Modal\Interruptive> $modals collected for rendering after the table
     */
    private function cell(
        SlotObject $slot,
        Team $team,
        int $number,
        int $bookedBy,
        int $ownReservation,
        string $date,
        bool $mayBook,
        string $ownTimeTeam,
        array &$modals,
        bool &$conflict
    ): string {
        $started = $slot->startsAt($date) <= time();
        // own booking: real reservation id (> 0) or a booking of the trainer preview (< 0)
        if ($ownReservation !== 0) {
            $html = $this->ownLabel($team, $number);
            if (!$started && $this->mayCancel($ownReservation)) {
                $modal = $this->cancelModal($ownReservation, $this->appointmentText($slot->from . '–' . $slot->to, $team, $number));
                $modals[] = $modal;
                $html .= $this->render2($this->ui->button()->shy($this->txt('view_cancel'), '')->withOnClick($modal->getShowSignal()));
            }
            return '<td class="xsa-own">' . $html . '</td>';
        }
        if ($bookedBy > 0) {
            // no names: privacy of the other trainers
            return '<td class="xsa-taken">' . $this->e($this->txt('view_cell_taken')) . '</td>';
        }
        if ($started) {
            return '<td class="xsa-none">–</td>';
        }
        if (!$mayBook) {
            return '<td class="xsa-info">' . $this->e($this->txt('view_cell_free')) . '</td>';
        }
        if ($ownTimeTeam !== '') {
            $conflict = true;
            $why = sprintf($this->txt('view_book_conflict'), $ownTimeTeam);
            return '<td class="xsa-free" title="' . $this->e($why) . '">'
                . $this->render2($this->bookButton($team, $number, $slot)->withAriaLabel($why)->withUnavailableAction()) . '</td>';
        }
        $modal = $this->bookModal($team, $number, $slot->objectId, $slot);
        $modals[] = $modal;
        return '<td class="xsa-free">' . $this->render2($this->bookButton($team, $number, $slot)->withOnClick($modal->getShowSignal())) . '</td>';
    }

    /** Teams with an own old pool (before "Set up booking"): link per team. */
    private function legacyPools(string $title): string
    {
        $items = [];
        foreach ($this->teams as $number => $team) {
            $pool = $this->pools[$team->id];
            $items[] = $this->e($this->text->shortLabel($team, $number)) . ': ' . ($pool !== null
                ? $this->render2($this->ui->link()->standard($this->txt('view_book'), $pool->getLink()))
                : $this->e($this->txt('view_no_pool')));
        }
        return $this->render2($this->ui->panel()->standard($title, $this->ui->listing()->unordered($items)));
    }

    private function cancelModal(int $reservationId, string $text): \ILIAS\UI\Component\Modal\Interruptive
    {
        $this->ctrl()->setParameter($this->gui, self::PARAM_RSV, $reservationId);
        $action = $this->ctrl()->getFormAction($this->gui, 'confirmCancelBooking');
        $this->ctrl()->setParameter($this->gui, self::PARAM_RSV, null);
        return $this->ui->modal()->interruptive(
            $this->e($this->txt('view_cancel')),
            $this->e($this->txt('view_cancel_confirm') . ' ' . $text),
            $action
        )->withActionButtonLabel($this->e($this->txt('view_cancel')));
    }

    /** Short confirmation "Book 14:00–14:30 with Team 1, room 102?" posting to confirmBookSlot. */
    private function bookModal(Team $team, int $number, int $objectId, ?SlotObject $slot): \ILIAS\UI\Component\Modal\Interruptive
    {
        $this->ctrl()->setParameter($this->gui, self::PARAM_OBJ, $objectId);
        $action = $this->ctrl()->getFormAction($this->gui, 'confirmBookSlot');
        $this->ctrl()->setParameter($this->gui, self::PARAM_OBJ, null);
        $message = sprintf(
            $this->txt('view_book_confirm'),
            $slot !== null ? $slot->from . '–' . $slot->to : '',
            $this->text->shortLabel($team, $number),
            $team->room !== '' ? $team->room : '–'
        );
        return $this->ui->modal()->interruptive($this->e($this->txt('view_book_modal')), $this->e($message), $action)
            ->withActionButtonLabel($this->e($this->txt('view_book_do')));
    }

    /** @return array<string, string> start time ("14:00") the user has booked already => "Team 1 (102)" */
    private function ownTimes(TrainerBooking $booking, int $userId): array
    {
        $times = [];
        foreach ($this->myReservations($booking, $userId) as $r) {
            if ($r['slot'] !== null) {
                $times[$r['slot']->from] = $this->teamParen($r['team'], $r['number']);
            }
        }
        return $times;
    }

    // ---------------------------------------------------------------------
    // Your appointments ("Ihre Termine")
    // ---------------------------------------------------------------------

    /**
     * Own reservations of all teams, ordered by time.
     *
     * @return list<array{id: int, team: Team, number: int, pool: BookingPool, slot: ?SlotObject, from: int, time: string}>
     */
    private function myReservations(?TrainerBooking $booking, int $userId): array
    {
        $date = (string) $this->gui->getEntry()->eventDate;
        $result = [];
        if ($this->gui->isPreview()) {
            // trainer preview: own real bookings plus the bookings of this session (id = -object id);
            // a session booking whose appointment was booked for real meanwhile is dropped
            $result = $this->realReservations($booking, $userId, $date);
            foreach ($this->previewBookings() as $objectId) {
                if (!\ilBookingReservation::isObjectAvailableNoSchedule($objectId)) {
                    continue;
                }
                $slot = $booking?->slotOf($objectId);
                foreach ($this->teams as $number => $team) {
                    if ($slot !== null && $slot->teamId === $team->id && $this->pools[$team->id] !== null) {
                        $result[] = [
                            'id' => -$objectId,
                            'team' => $team,
                            'number' => $number,
                            'pool' => $this->pools[$team->id],
                            'slot' => $slot,
                            'from' => $slot->startsAt($date),
                            'time' => $slot->from . '–' . $slot->to,
                        ];
                    }
                }
            }
            usort($result, static fn(array $a, array $b) => [$a['from'], $a['number']] <=> [$b['from'], $b['number']]);
            return $result;
        }
        $result = $this->realReservations($booking, $userId, $date);
        usort($result, static fn(array $a, array $b) => [$a['from'], $a['number']] <=> [$b['from'], $b['number']]);
        return $result;
    }

    /** @return list<array{id: int, team: Team, number: int, pool: BookingPool, slot: ?SlotObject, from: int, time: string}> */
    private function realReservations(?TrainerBooking $booking, int $userId, string $date): array
    {
        $result = [];
        foreach ($this->teams as $number => $team) {
            $pool = $this->pools[$team->id];
            if ($pool === null) {
                continue;
            }
            foreach ($pool->getReservations($userId) as $r) {
                $slot = $booking?->slotOf($r['object_id']);
                $result[] = [
                    'id' => $r['id'],
                    'team' => $team,
                    'number' => $number,
                    'pool' => $pool,
                    'slot' => $slot,
                    'from' => $slot !== null ? $slot->startsAt($date) : $r['from'],
                    'time' => $slot !== null ? $slot->from . '–' . $slot->to : BookingPool::formatSlot($r['from'], $r['to']),
                ];
            }
        }
        return $result;
    }

    /** Real bookings cannot be cancelled in the trainer preview (nothing is saved there). */
    private function mayCancel(int $reservationId): bool
    {
        return !$this->gui->isPreview() || $reservationId < 0;
    }

    /**
     * When trainers get which mail and how they change appointments,
     * following the switches under Settings > Notifications of the day.
     */
    private function mailHint(): string
    {
        $s = (new DaySettingsRepository($this->dic->database()))->get($this->gui->getEntry()->id);
        $mails = [];
        if ($s->notifyBooking && $s->notifyCancel) {
            $mails[] = $this->txt('view_hint_mail_both');
        } elseif ($s->notifyBooking) {
            $mails[] = $this->txt('view_hint_mail_book');
        } elseif ($s->notifyCancel) {
            $mails[] = $this->txt('view_hint_mail_cancel');
        }
        $days = $s->remindsBefore();
        if ($days > 0) {
            $mails[] = sprintf($this->txt($days === 1 ? 'view_hint_remind_one' : 'view_hint_remind'), $days);
        }
        if ($mails === []) {
            return '<p>' . $this->e($this->txt('view_hint_no_mail')) . '</p>';
        }
        return '<p><strong>' . $this->e($this->txt('view_hint_mail_title')) . '</strong> '
            . $this->e(implode(' ', $mails) . ' ' . $this->txt('view_hint_mailbox')) . '<br>'
            . '<strong>' . $this->e($this->txt('view_hint_change_title')) . '</strong> '
            . $this->e($this->txt('view_hint_change')) . '</p>';
    }

    /** "✓ Ihr Termin" and below small "Team 1 · 102". */
    private function ownLabel(Team $team, int $number): string
    {
        return '<span class="xsa-own-label">' . $this->e($this->txt('view_cell_booked')) . '</span>'
            . '<small class="xsa-own-team">' . $this->e($this->teamRoom($team, $number)) . '</small>';
    }

    private function myBookings(): string
    {
        $title = $this->txt('view_my_bookings');
        $date = (string) $this->gui->getEntry()->eventDate;
        $userId = (int) $this->dic->user()->getId();
        $booking = $this->booking();
        $mine = $this->myReservations($booking, $userId);
        $items = [];
        $modals = [];
        foreach ($mine as $r) {
            $text = $this->appointmentText($r['time'], $r['team'], $r['number']);
            $action = '';
            $slot = $r['slot'];
            if ($slot !== null && $slot->startsAt($date) > time() && $this->mayCancel($r['id'])) {
                $modal = $this->cancelModal($r['id'], $text);
                $modals[] = $modal;
                $action = $this->render2($this->ui->button()->standard($this->txt('view_cancel'), '')->withOnClick($modal->getShowSignal()));
            } elseif ($slot === null) {
                $action = $this->render2($this->ui->link()->standard($this->txt('view_cancel_in_pool'), $r['pool']->getLink()));
            }
            // one row per appointment: time, team and the cancel button in columns
            $items[] = '<tr><td>' . $this->e($r['time']) . '</td><td>'
                . $this->e($this->teamParen($r['team'], $r['number'])) . '</td><td>' . $action . '</td></tr>';
        }
        $content = [];
        $content[] = $items === []
            ? $this->ui->messageBox()->info($this->txt('view_my_bookings_none'))
            : $this->ui->legacy('<table class="table table-condensed xsa-my-bookings"><thead><tr><th scope="col">'
                . $this->e($this->txt('view_col_time')) . '</th><th scope="col">' . $this->e($this->txt('bks_columns_team'))
                . '</th><th scope="col"><span class="sr-only">' . $this->e($this->txt('view_cancel')) . '</span></th></tr></thead><tbody>'
                . implode('', $items) . '</tbody></table>');
        $max = $booking?->limit() ?? 0;
        if ($max > 0) {
            $inPool = count(array_filter($mine, static fn(array $r) => $r['slot'] !== null));
            $content[] = $this->ui->legacy('<p>' . $this->e(sprintf($this->txt('view_remaining'), max(0, $max - $inPool), $max)) . '</p>');
        }
        if ($items !== []) {
            $content[] = $this->ui->legacy('<p>' . $this->e($this->txt('view_my_bookings_info')) . '</p>');
        }
        $content[] = $this->ui->legacy($this->mailHint());
        return $this->render2($this->ui->panel()->standard($title, $content)) . $this->render2($modals);
    }

    /** "14:00–14:30 · Team 1 · Raum 102" */
    private function appointmentText(string $time, Team $team, int $number): string
    {
        return implode(' · ', array_filter([$time, $this->teamParen($team, $number)], 'strlen'));
    }

    /** "Team 1 (102)": the team prominent, the room in brackets. */
    private function teamParen(Team $team, int $number): string
    {
        return $this->text->shortLabel($team, $number) . (trim($team->room) !== '' ? ' (' . trim($team->room) . ')' : '');
    }

    /**
     * "Book" with the team in a small second line; the accessible label
     * names team and time ("Team 1, 14:00–14:30 buchen").
     */
    private function bookButton(Team $team, int $number, SlotObject $slot): \ILIAS\UI\Component\Button\Standard
    {
        $label = '<span class="xsa-book-main">' . $this->e($this->txt('view_book_do')) . '</span>'
            . '<small class="xsa-book-team">' . $this->e($this->teamRoom($team, $number)) . '</small>';
        return $this->ui->button()->standard($label, '')->withAriaLabel(sprintf(
            $this->txt('view_book_aria'),
            $this->text->shortLabel($team, $number),
            $slot->from . '–' . $slot->to
        ));
    }

    // ---------------------------------------------------------------------
    // Overview for teachers and administrators ("Übersicht")
    // ---------------------------------------------------------------------

    /** Teachers of a team, administrators/tutors of the group and users with "write". */
    public function isStaff(): bool
    {
        if ($this->gui->isPreview()) {
            return false;
        }
        if ($this->gui->mayWrite()) {
            return true;
        }
        $userId = (int) $this->dic->user()->getId();
        foreach ($this->teams as $team) {
            if (in_array($userId, $team->userIds, true)) {
                return true;
            }
        }
        $grp = $this->setup->grpRefId;
        if ($grp > 0 && \ilObject::_exists($grp, true) && !\ilObject::_isInTrash($grp)) {
            $members = \ilGroupParticipants::_getInstanceByObjId((int) \ilObject::_lookupObjId($grp));
            return $members->isAdmin($userId) || $members->isTutor($userId);
        }
        return false;
    }

    // ---------------------------------------------------------------------
    // Commands: book and cancel (after the confirmation modal)
    // ---------------------------------------------------------------------

    public function execute(string $command): string
    {
        return match ($command) {
            'confirmBookSlot' => $this->doBook(),
            'filterTeams' => $this->filterTeams(),
            'setLayout' => $this->setLayout(),
            'exportPlanExcel', 'exportPlanCsv', 'printPlan' => $this->staff()->execute($command),
            'confirmCancelBooking' => $this->doCancel(),
            // old links (confirmation pages before 0.22.0): back to the view
            default => $this->backToView(),
        };
    }

    /** Back to the view; with an anchor the page opens at that place instead of the top. */
    private function backToView(?string $anchor = null): string
    {
        $this->ctrl()->redirect($this->gui, 'showEntry', $anchor);
        return '';
    }

    private function doBook(): string
    {
        [$team, $slot] = $this->requestedSlot();
        $number = (int) array_search($team, $this->teams, true);
        if ($this->gui->isPreview()) {
            return $this->previewBook($slot, $team, $number);
        }
        $booking = $this->booking();
        $result = $booking === null ? TrainerBooking::NO_ACCESS : $booking->book($slot->objectId, (int) $this->dic->user()->getId());
        if ($result === TrainerBooking::OK && $booking->lastReservationId > 0) {
            $rsvId = $booking->lastReservationId;
            BookingNotifier::quietly(fn() => (new BookingNotifier($this->dic->database(), $this->plugin, $this->gui->getEntry()))->booked($rsvId));
        }
        // sent twice (double click): the appointment is already the user's, that is a success
        $ok = $result === TrainerBooking::OK || $result === TrainerBooking::ALREADY_MINE;
        $this->message(
            $ok ? 'success' : 'failure',
            $ok
                ? sprintf($this->txt('view_book_success'), $this->appointmentText($slot->from . '–' . $slot->to, $team, $number))
                : $this->txt('view_book_result_' . $result)
        );
        return $this->backToView();
    }

    private function doCancel(): string
    {
        $booking = $this->booking();
        $rsvId = $this->int(self::PARAM_RSV, false);
        $userId = (int) $this->dic->user()->getId();
        $text = '';
        foreach ($this->myReservations($booking, $userId) as $r) {
            if ($r['id'] === $rsvId) {
                $text = $this->appointmentText($r['time'], $r['team'], $r['number']);
            }
        }
        if ($this->gui->isPreview()) {
            $this->storePreviewBookings(array_values(array_diff($this->previewBookings(), [-$rsvId])));
            $this->message('info', sprintf($this->txt('preview_not_cancelled'), $text));
            return $this->backToView();
        }
        $result = $booking === null ? TrainerBooking::NO_ACCESS : $booking->cancel($rsvId, $userId);
        if ($result === TrainerBooking::OK) {
            BookingNotifier::quietly(fn() => (new BookingNotifier($this->dic->database(), $this->plugin, $this->gui->getEntry()))->cancelled($rsvId));
        }
        $this->message(
            $result === TrainerBooking::OK ? 'success' : 'failure',
            $result === TrainerBooking::OK && $text !== ''
                ? sprintf($this->txt('view_cancel_success'), $text)
                : $this->txt('view_cancel_result_' . $result)
        );
        return $this->backToView();
    }

    // ---------------------------------------------------------------------
    // Trainer preview: bookings only in the session (until logout)
    // ---------------------------------------------------------------------

    /** @return list<int> appointment objects "booked" in the trainer preview of this entry */
    private function previewBookings(): array
    {
        $all = \ilSession::get(self::SESSION_PREVIEW);
        $ids = is_array($all) ? ($all[$this->gui->getEntry()->id] ?? []) : [];
        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    /** @param list<int> $objectIds */
    private function storePreviewBookings(array $objectIds): void
    {
        $this->store(self::SESSION_PREVIEW, array_values($objectIds));
    }

    private function previewLimitReached(TrainerBooking $booking): bool
    {
        $limit = $booking->limit();
        return $limit > 0 && count($this->previewBookings()) >= $limit;
    }

    /** Same checks as a real booking, but only kept in the session: no reservation, no mail. */
    private function previewBook(SlotObject $slot, Team $team, int $number): string
    {
        $booking = $this->booking();
        $mine = $this->previewBookings();
        $date = (string) $this->gui->getEntry()->eventDate;
        $taken = in_array($slot->objectId, $mine, true) || !\ilBookingReservation::isObjectAvailableNoSchedule($slot->objectId);
        // own real bookings and session bookings at the same time
        $sameTime = $booking !== null && isset($this->ownTimes($booking, (int) $this->dic->user()->getId())[$slot->from]);
        $result = match (true) {
            $booking === null => TrainerBooking::NO_ACCESS,
            $slot->startsAt($date) <= time() => TrainerBooking::TOO_LATE,
            $this->previewLimitReached($booking) => TrainerBooking::LIMIT,
            $taken || $sameTime => TrainerBooking::NOT_FREE,
            default => TrainerBooking::OK,
        };
        if ($result !== TrainerBooking::OK) {
            $this->message('failure', $this->txt('view_book_result_' . $result));
            return $this->backToView();
        }
        $mine[] = $slot->objectId;
        $this->storePreviewBookings($mine);
        $this->message('success', sprintf($this->txt('preview_not_booked'), $this->appointmentText($slot->from . '–' . $slot->to, $team, $number)));
        return $this->backToView();
    }

    /** @return array{0: Team, 1: SlotObject} the requested appointment object of a team of this day */
    private function requestedSlot(): array
    {
        $slot = $this->booking()?->slotOf($this->int(self::PARAM_OBJ, false));
        foreach ($this->teams as $team) {
            if ($slot !== null && $team->id === $slot->teamId) {
                return [$team, $slot];
            }
        }
        $this->message('failure', $this->txt('view_book_result_' . TrainerBooking::NOT_FREE));
        $this->ctrl()->redirect($this->gui, 'showEntry');
    }

    private function int(string $name, bool $post): int
    {
        $wrapper = $post ? $this->dic->http()->wrapper()->post() : $this->dic->http()->wrapper()->query();
        if (!$wrapper->has($name)) {
            // the confirmation of ilConfirmationGUI posts addItem values as arrays
            return 0;
        }
        $refinery = $this->dic->refinery();
        $value = $wrapper->retrieve($name, $refinery->byTrying([
            $refinery->kindlyTo()->int(),
            $refinery->custom()->transformation(static fn($v) => is_array($v) ? (int) reset($v) : 0),
        ]));
        return (int) $value;
    }

    private function booking(): ?TrainerBooking
    {
        $date = $this->gui->getEntry()->eventDate;
        if ($date === null) {
            return null;
        }
        $booking = new TrainerBooking($this->dic, $this->setup, $date);
        return $booking->poolRefId() > 0 ? $booking : null;
    }

    private function ctrl(): \ilCtrlInterface
    {
        return $this->dic->ctrl();
    }

    private function message(string $type, string $text): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function render2(mixed $component): string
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
