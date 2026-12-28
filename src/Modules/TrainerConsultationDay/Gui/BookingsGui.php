<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookedBy;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotCounter;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\UI\ListTable;

/**
 * Management tab "Bookings": slots and reservations of the teams, read
 * live from the native booking pools (nothing is copied), with CSV
 * export like core tables (ilTable2GUI).
 */
final class BookingsGui
{
    public const COMMANDS = ['bookings', 'exportBookings', 'bookingOverview'];

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private TeamText $text;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->text = new TeamText($plugin);
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'exportBookings' => $this->export(),
            // step "5. Bookings › Overview": the overview of the management view
            // no extra status line: the key figures and the summary show the bookings
            'bookingOverview' => $this->overview(),
            default => $this->show(),
        };
    }

    /** Figures and timetable; "Trainer view" for who manages the day (there is no other page for it). */
    private function overview(): string
    {
        if ($this->gui->mayWrite() && $this->gui->mayCommand('settings')) {
            $this->dic->toolbar()->addComponent($this->ui->button()->standard(
                $this->txt('preview_start'),
                $this->dic->ctrl()->getLinkTarget($this->gui, 'startPreview')
            ));
        }
        return (new ViewGui($this->gui, $this->plugin))->renderManagerOverview();
    }

    /** @return array{booked: int, total: int} letters (companies) with at least one booking, all letters */
    public function companyCounts(): array
    {
        $data = $this->collect();
        return ['booked' => $data['total'] - count($data['without']), 'total' => $data['total']];
    }

    private function show(): string
    {
        $data = $this->collect();
        $this->dic->toolbar()->addComponent($this->ui->button()->standard(
            $this->txt('bookings_export'),
            $this->dic->ctrl()->getLinkTarget($this->gui, 'exportBookings')
        ));
        $html = '<p>' . $this->e($this->txt('bookings_info')) . '</p>';
        if ($data['teams'] === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('view_teams_none')));
        }

        // summary
        $without = $data['without'];
        $summary = sprintf($this->txt('bookings_summary'), count($data['bookings']), count($without));
        $html .= $this->render($this->ui->messageBox()->info($this->e($summary)));
        if ($without !== []) {
            $html .= $this->render($this->ui->panel()->secondary()->legacy(
                $this->txt('bookings_without'),
                $this->ui->legacy($this->render($this->ui->listing()->unordered(
                    array_map(fn(Recipient $r) => $this->e($r->getDisplayName()), $without)
                )))
            ));
        }

        // teams
        $column = $this->ui->table()->column();
        $records = [];
        foreach ($data['teams'] as $row) {
            $records[] = [
                'id' => (string) $row['number'],
                'data' => [
                    'number' => $row['number'],
                    'team' => ListTable::text($row['team']),
                    'teachers' => ListTable::multiline(implode("\n", $row['teachers'])),
                    'room' => ListTable::text($row['room']),
                    'pool' => $row['pool'] !== null
                        ? $this->render($this->ui->link()->standard(ListTable::text($row['pool']->getTitle()), $row['pool']->getLink())->withOpenInNewViewport(true))
                        : ListTable::text($this->txt('bookings_no_pool')),
                    'booked' => $row['booked'],
                    'free' => $row['free'] ?? '–',
                    'total' => $row['total'] ?? '–',
                ],
            ];
        }
        $html .= (new ListTable('xsa_tcd_booking_teams', $this->txt('bookings_teams'), [
            'number' => $column->number($this->txt('tcd_team_number')),
            'team' => $column->text($this->txt('tcd_team_name')),
            'teachers' => $column->text($this->txt('tcd_team_teachers'))->withIsSortable(false),
            'room' => $column->text($this->txt('tcd_team_room')),
            'pool' => $column->text($this->txt('tcd_team_pool'))->withIsSortable(false),
            'booked' => $column->number($this->txt('bookings_booked')),
            'free' => $column->text($this->txt('bookings_free'))->withIsSortable(false),
            'total' => $column->text($this->txt('bookings_total'))->withIsSortable(false),
        ], $records))->render();

        // bookings
        if ($data['bookings'] === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('bookings_none')));
        }
        $records = [];
        foreach ($data['bookings'] as $no => $b) {
            $records[] = [
                'id' => (string) $no,
                'data' => [
                    'team' => ListTable::text($b['team']),
                    'slot' => ListTable::text($b['slot']),
                    'user' => ListTable::text($b['user']),
                    'trainees' => ListTable::multiline($b['trainees']),
                ],
                'sort' => ['team' => sprintf('%05d', $b['number']), 'slot' => sprintf('%012d', $b['from']), 'user' => $b['user']],
            ];
        }
        return $html . (new ListTable('xsa_tcd_bookings', $this->txt('bookings_list'), [
            'team' => $column->text($this->txt('tcd_team_name')),
            'slot' => $column->text($this->txt('bookings_slot')),
            'user' => $column->text($this->txt('bookings_user')),
            'trainees' => $column->text($this->txt('bookings_trainees'))->withIsSortable(false),
        ], $records))->render();
    }

    /** CSV of all bookings (teams without booking get one row), like ilTable2GUI. */
    private function export(): string
    {
        $data = $this->collect();
        $csv = new \ilCSVWriter();
        $csv->setSeparator(';');
        $header = [
            $this->txt('tcd_team_number'), $this->txt('tcd_team_name'), $this->txt('tcd_team_teachers'),
            $this->txt('tcd_team_room'), $this->txt('bookings_booked'), $this->txt('bookings_free'),
            $this->txt('bookings_total'), $this->txt('bookings_slot'), $this->txt('bookings_user'),
            $this->txt('bookings_trainees'),
        ];
        $this->csvRow($csv, $header);
        foreach ($data['teams'] as $team) {
            $bookings = array_filter($data['bookings'], static fn(array $b) => $b['number'] === $team['number']);
            $base = [
                (string) $team['number'], $team['team'], implode(', ', $team['teachers']), $team['room'],
                (string) $team['booked'], (string) ($team['free'] ?? ''), (string) ($team['total'] ?? ''),
            ];
            if ($bookings === []) {
                $this->csvRow($csv, [...$base, '', '', '']);
            }
            foreach ($bookings as $b) {
                $this->csvRow($csv, [...$base, $b['slot'], $b['user'], str_replace("\n", ', ', $b['trainees'])]);
            }
        }
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->gui->getEntry()->title) ?: 'bookings';
        \ilUtil::deliverData("\xEF\xBB\xBF" . $csv->getCSVString(), $name . '_' . date('Y-m-d') . '.csv', 'text/csv');
        exit;
    }

    /** @param list<string> $values */
    private function csvRow(\ilCSVWriter $csv, array $values): void
    {
        foreach ($values as $value) {
            // no formulas in spreadsheet programs
            $csv->addColumn(preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value);
        }
        $csv->addRow();
    }

    /**
     * Everything read live: teams with their pools, all reservations of
     * the day and trainers (recipients) without a booking.
     *
     * @return array{teams: list<array<string, mixed>>, bookings: list<array<string, mixed>>, without: list<Recipient>}
     */
    private function collect(): array
    {
        $db = $this->dic->database();
        $entry = $this->gui->getEntry();
        $date = $entry->eventDate;
        $sources = new SourceRepository($db);
        $recipients = (new RecipientGrouper())->group($sources->getTrainees($entry->id), $sources->getGroupColumn($entry->id));
        $bookedBy = BookedBy::ofEntry($db, $entry->id, $recipients);
        $booked = [];
        $teams = [];
        $bookings = [];
        $setup = (new BookingSetupRepository($db))->get($entry->id);
        $slots = (new SlotObjectRepository($db))->byObject($entry->id);
        foreach (TeamText::numbered((new TeamRepository($db))->getByEntry($entry->id)) as $number => $team) {
            $pool = BookingSetupService::poolOfTeam($team, $setup, array_values($slots));
            $reservations = $pool?->getReservations() ?? [];
            $total = $pool?->getTotal();
            $label = $this->text->shortLabel($team, $number);
            $teams[] = [
                'number' => $number,
                'team' => $label,
                'teachers' => $this->text->teachers($team),
                'room' => $team->room,
                'pool' => $pool,
                'booked' => count($reservations),
                'free' => $pool !== null ? SlotCounter::free($total, count($reservations)) : null,
                'total' => $total,
            ];
            foreach ($reservations as $r) {
                $email = (string) \ilObjUser::_lookupEmail($r['user_id']);
                $booked[$r['user_id']] = $email;
                $slot = $slots[$r['object_id']] ?? null;
                $bookings[] = [
                    'number' => $number,
                    'team' => $label,
                    'from' => $slot !== null ? $slot->startsAt((string) $date) : $r['from'],
                    'slot' => $slot !== null ? $slot->from . '–' . $slot->to : (BookingPool::formatSlot($r['from'], $r['to']) ?: $r['object']),
                    'user' => $this->text->user($r['user_id']),
                    'trainees' => $this->trainees($bookedBy->recipient($r['user_id'], $email)),
                ];
            }
        }
        return ['teams' => $teams, 'bookings' => $bookings, 'without' => $bookedBy->without($booked), 'total' => count($recipients)];
    }

    /** Company and trainees of the trainer, if known from the imported data. */
    private function trainees(?Recipient $recipient): string
    {
        return implode("\n", self::traineeLines($recipient));
    }

    /**
     * "Company", "Firstname Lastname (class)", ... of a trainer.
     *
     * @return list<string>
     */
    public static function traineeLines(?Recipient $recipient): array
    {
        if ($recipient === null) {
            return [];
        }
        $lines = [];
        $company = $recipient->get(F::COMPANY->value);
        if ($company !== '') {
            $lines[] = $company;
        }
        foreach ($recipient->getTrainees() as $t) {
            $lines[] = trim($t->get(F::TRAINEE_FIRST_NAME->value) . ' ' . $t->get(F::TRAINEE_LAST_NAME->value))
                . ($t->get(F::TRAINEE_CLASS->value) !== '' ? ' (' . $t->get(F::TRAINEE_CLASS->value) . ')' : '');
        }
        return $lines;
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
