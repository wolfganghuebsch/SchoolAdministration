<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObject;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\TrainerBooking;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MissingLetterData;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MissingRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlausibilityService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\Recipients\TraineeFilter;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * "Overview" of a consultation day for staff, read live from the native
 * booking pool (nothing is copied):
 * - teachers (team member or group admin/tutor, no "write"): the
 *   appointments of their own team(s) with company, trainer, contact,
 *   note and trainees,
 * - managers ("write"): key figures, companies without booking, the grid
 *   (times x teams) with the company per cell and details on click,
 *   export (Excel, CSV) and a print view with two door signs per A4 page (door
 *   sign).
 * Trainers never see this; staff see the trainer view only through the
 * trainer preview.
 */
final class StaffOverviewGui
{
    public const COMMANDS = ['exportPlanExcel', 'exportPlanCsv', 'printPlan', 'printMissing', 'saveMissingColumns'];

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private TeamText $text;
    /** @var array<int, array{user_id: int, company: string, name: string, email: string, trainees: list<string>, note: string}>|null object id => booking */
    private ?array $bookings = null;
    /** @var list<Recipient>|null */
    private ?array $without = null;
    /** @var list<array<string, mixed>>|null rows of the missing letter data */
    private ?array $missing = null;

    /**
     * @param array<int, Team> $teams number => team
     */
    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin,
        private readonly array $teams,
        private readonly BookingSetup $setup,
        private readonly ?TrainerBooking $booking
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->text = new TeamText($plugin);
    }

    // ---------------------------------------------------------------------
    // Teachers: appointments of the own team(s)
    // ---------------------------------------------------------------------

    /** Teams of the user as teacher; a group admin without a team sees all teams. */
    public function myTeams(int $userId): array
    {
        $mine = array_filter($this->teams, static fn(Team $t) => in_array($userId, $t->userIds, true));
        return $mine !== [] ? $mine : $this->teams;
    }

    public function renderTeacher(int $userId): string
    {
        $html = '<p>' . $this->e($this->txt('staff_teacher_info')) . '</p>';
        if ($this->booking === null) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('view_overview_no_pool')));
        }
        $panels = [];
        foreach ($this->myTeams($userId) as $number => $team) {
            $slots = $this->slotsOf($team);
            $booked = count(array_filter($slots, fn(SlotObject $s) => isset($this->bookings()[$s->objectId])));
            $column = $this->ui->table()->column();
            $records = [];
            foreach ($slots as $slot) {
                $b = $this->bookings()[$slot->objectId] ?? null;
                $records[] = [
                    'id' => (string) $slot->objectId,
                    'data' => [
                        'time' => '<strong>' . $this->e($slot->from . '–' . $slot->to) . '</strong>',
                        'company' => $b === null ? $this->e($this->txt('view_overview_free')) : $this->e($b['company']),
                        'trainer' => $b === null ? '' : $this->e($b['name']),
                        'contact' => $b === null || $b['email'] === '' ? '' : $this->mailLink($b['email']),
                        'trainees' => $b === null ? '' : implode('<br>', array_map([$this, 'e'], $b['trainees'])),
                        'note' => $b === null ? '' : nl2br($this->e($b['note'])),
                    ],
                    'sort' => ['time' => $slot->from],
                ];
            }
            $table = new ListTable('xsa_tcd_teacher_' . $team->id, $this->txt('staff_my_appointments'), [
                'time' => $column->text($this->txt('view_col_time')),
                'company' => $column->text($this->txt('tcd_field_company'))->withIsSortable(false),
                'trainer' => $column->text($this->txt('staff_trainer'))->withIsSortable(false),
                'contact' => $column->text($this->txt('staff_contact'))->withIsSortable(false),
                'trainees' => $column->text($this->txt('bookings_trainees'))->withIsSortable(false),
                'note' => $column->text($this->txt('staff_note'))->withIsSortable(false),
            ], $records, 200);
            $head = $this->ui->listing()->descriptive([
                $this->txt('tcd_team_room') => $this->e(trim($team->room) !== '' ? trim($team->room) : '–'),
                $this->txt('tcd_team_teachers') => $this->e(implode(', ', $this->text->teachers($team)) ?: '–'),
                $this->txt('staff_booked') => $this->e(sprintf($this->txt('view_overview_count'), $booked, count($slots))),
            ]);
            $panels[] = $this->ui->panel()->standard(
                $this->e($this->text->shortLabel($team, $number) . (trim($team->room) !== '' ? ' (' . trim($team->room) . ')' : '')),
                [$head, $this->ui->legacy($table->render())]
            );
        }
        return $html . $this->render($panels);
    }

    // ---------------------------------------------------------------------
    // Managers: key figures, grid, export, print
    // ---------------------------------------------------------------------

    public function renderManager(): string
    {
        $html = Intro::html($this->plugin, 'staff_manager_info');
        if ($this->booking === null) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('view_overview_no_pool'))) . $this->missingData();
        }
        $toolbar = $this->dic->toolbar();
        $toolbar->addComponent($this->ui->button()->standard($this->txt('staff_export_excel'), $this->link('exportPlanExcel')));
        $toolbar->addComponent($this->ui->button()->standard($this->txt('staff_export_csv'), $this->link('exportPlanCsv')));
        $toolbar->addComponent($this->ui->link()->standard($this->txt('staff_print'), $this->link('printPlan'))->withOpenInNewViewport(true));
        // reminder mail to the companies without a booking, and its text
        $toolbar->addSeparator();
        $toolbar->addComponent($this->ui->button()->standard($this->txt('rem_button'), ReminderMailGui::link($this->gui, 'reminderMail')));
        $toolbar->addComponent($this->ui->button()->standard($this->txt('rem_edit_text'), ReminderMailGui::link($this->gui, 'reminderText')));
        $last = (new ReminderMailGui($this->gui, $this->plugin))->lastSent();
        if ($last !== '') {
            $toolbar->addText($this->e($last));
        }

        return $html . $this->figures() . $this->withoutBooking() . $this->missingData() . $this->grid();
    }

    /** Key figures as cards: booked / total, companies with and without booking, per team. */
    private function figures(): string
    {
        $total = 0;
        $booked = 0;
        $perTeam = [];
        foreach ($this->teams as $number => $team) {
            $slots = $this->slotsOf($team);
            $b = count(array_filter($slots, fn(SlotObject $s) => isset($this->bookings()[$s->objectId])));
            $total += count($slots);
            $booked += $b;
            $perTeam[$this->text->shortLabel($team, $number)] = $this->e(sprintf($this->txt('view_overview_count'), $b, count($slots)));
        }
        $companies = count(array_unique(array_map(
            static fn(array $b) => mb_strtolower($b['company'] !== '' ? $b['company'] : (string) $b['user_id']),
            $this->bookings()
        )));
        $card = fn(string $title, string $value) => $this->ui->card()->standard($this->e($title))
            ->withSections([$this->ui->legacy('<p class="xsa-figure">' . $this->e($value) . '</p>')]);
        $deck = $this->ui->deck([
            $card($this->txt('staff_fig_booked'), sprintf($this->txt('view_overview_count'), $booked, $total)),
            $card($this->txt('staff_fig_companies'), (string) $companies),
            $card($this->txt('staff_fig_without'), (string) count($this->without())),
            $card($this->txt('staff_fig_missing'), (string) $this->lettersMissing()),
        ])->withSmallCardsSize();
        return $this->render($deck)
            . $this->render($this->ui->panel()->secondary()->legacy(
                $this->txt('staff_fig_per_team'),
                $this->ui->legacy($this->render($this->ui->listing()->descriptive($perTeam)))
            ));
    }

    /** Companies of the data list without booking, with a mail link. */
    private function withoutBooking(): string
    {
        $without = $this->without();
        if ($without === []) {
            return '';
        }
        $items = array_map(function (Recipient $r): string {
            $email = $r->getEmail();
            return $this->e($r->getDisplayName()) . ($email !== '' ? ' – ' . $this->mailLink($email) : '');
        }, $without);
        return $this->render($this->ui->panel()->secondary()->legacy(
            sprintf($this->txt('staff_without_title'), count($without)),
            $this->ui->legacy($this->render($this->ui->listing()->unordered($items)))
        ));
    }

    /**
     * "Missing data in the letters": one row per trainee with class, name,
     * company, what is missing and what was entered since (stays listed),
     * the print view for the office, and further columns to check.
     */
    private function missingData(): string
    {
        $rows = $this->missing();
        $candidates = $this->missingService()->candidates($this->gui->getEntry()->id);
        $extra = (new MissingRepository($this->dic->database()))->extraColumns($this->gui->getEntry()->id);
        if ($rows === [] && $candidates === [] && $extra === []) {
            return '';
        }
        $content = [$this->ui->legacy(Intro::html($this->plugin, 'staff_missing_info'))];
        if ($rows !== []) {
            $content[] = $this->ui->link()->standard($this->txt('staff_missing_print'), $this->link('printMissing'))->withOpenInNewViewport(true);
            $column = $this->ui->table()->column();
            $records = [];
            foreach ($rows as $i => $r) {
                $records[] = [
                    'id' => (string) $i,
                    'data' => [
                        'class' => ListTable::text($r['class']),
                        'last' => ListTable::text($r['last']),
                        'first' => ListTable::text($r['first']),
                        'company' => ListTable::text($r['company']),
                        'open' => ListTable::text(implode(', ', $r['open'])),
                        'done' => ListTable::text($this->doneText($r['done'])),
                    ],
                    'sort' => ['open' => count($r['open'])],
                ];
            }
            $content[] = $this->ui->legacy((new ListTable('xsa_tcd_missing', $this->txt('staff_missing_table'), [
                'class' => $column->text($this->txt('staff_missing_class')),
                'last' => $column->text($this->txt('staff_missing_last')),
                'first' => $column->text($this->txt('staff_missing_first')),
                'company' => $column->text($this->txt('tcd_field_company')),
                'open' => $column->text($this->txt('staff_missing_open')),
                'done' => $column->text($this->txt('staff_missing_done'))->withIsSortable(false),
            ], $records, 50))->render());
        } else {
            $content[] = $this->ui->messageBox()->success($this->txt('staff_missing_none'));
        }
        $html = $this->render($this->ui->panel()->standard(
            sprintf($this->txt('staff_missing_title'), count(array_filter($rows, static fn(array $r) => $r['open'] !== []))),
            $content
        ));
        if ($candidates !== [] || $extra !== []) {
            $html .= $this->render($this->extraColumnsForm($candidates, $extra));
        }
        return $html;
    }

    /** @param list<array{field: string, value: string}> $done */
    private function doneText(array $done): string
    {
        return implode(', ', array_map(
            fn(array $d) => $d['field'] . ': ' . ($d['value'] !== '' ? $d['value'] : $this->txt('chk_empty_value')),
            $done
        ));
    }

    /**
     * "Also check these columns": mostly filled columns (with share) and
     * the ones chosen before.
     *
     * @param array<string, int> $candidates column => percent
     * @param list<string> $extra
     */
    private function extraColumnsForm(array $candidates, array $extra): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $options = [];
        foreach ($extra as $column) {
            $options[$column] = $column;
        }
        foreach ($candidates as $column => $percent) {
            $options[$column] = sprintf($this->txt('staff_missing_share'), $column, $percent);
        }
        $field = $this->ui->input()->field();
        return $this->ui->input()->container()->form()->standard($this->link('saveMissingColumns'), [
            'columns' => $field->multiSelect($this->txt('staff_missing_extra'), $options, $this->txt('staff_missing_extra_info'))
                ->withValue(array_values(array_intersect($extra, array_keys($options)))),
        ])->withSubmitLabel($this->txt('staff_missing_extra_save'));
    }

    private function saveMissingColumns(): void
    {
        $entryId = $this->gui->getEntry()->id;
        $candidates = $this->missingService()->candidates($entryId);
        $repo = new MissingRepository($this->dic->database());
        $allowed = array_merge(array_keys($candidates), $repo->extraColumns($entryId));
        $form = $this->extraColumnsForm($candidates, $repo->extraColumns($entryId))->withRequest($this->dic->http()->request());
        $data = $form->getData();
        $chosen = is_array($data) ? array_values(array_intersect(array_map('strval', (array) ($data['columns'] ?? [])), $allowed)) : null;
        if ($chosen !== null) {
            $repo->saveExtraColumns($entryId, $chosen);
            // the check shows the empty values of these columns too (with a suggestion of the same company)
            (new PlausibilityService($this->dic->database(), $this->dic->resourceStorage()))->check($entryId);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('staff_missing_extra_saved'), true);
        }
        $this->dic->ctrl()->redirect($this->gui, 'bookingOverview');
    }

    /** Print view for the office (browser: print or save as PDF), with an empty column for the correction. */
    private function printMissing(): void
    {
        $entry = $this->gui->getEntry();
        $tpl = $this->plugin->getTemplate('tpl.missing.html', true, true);
        $tpl->setVariable('TITLE', $this->e(sprintf($this->txt('staff_missing_print_title'), $entry->title)));
        $tpl->setVariable('HINT', $this->e($this->txt('staff_print_hint')));
        $tpl->setVariable('DATE', $this->e(date('d.m.Y')));
        foreach (['class' => 'staff_missing_class', 'last' => 'staff_missing_last', 'first' => 'staff_missing_first', 'company' => 'tcd_field_company',
            'open' => 'staff_missing_open', 'done' => 'staff_missing_done', 'fix' => 'staff_missing_fix'] as $var => $key) {
            $tpl->setVariable('COL_' . strtoupper($var), $this->e($this->txt($key)));
        }
        foreach ($this->missing() as $r) {
            $tpl->setCurrentBlock('row');
            $tpl->setVariable('CLASS', $this->e($r['class']));
            $tpl->setVariable('LAST', $this->e($r['last']));
            $tpl->setVariable('FIRST', $this->e($r['first']));
            $tpl->setVariable('COMPANY', $this->e($r['company']));
            $tpl->setVariable('OPEN', $this->e(implode(', ', $r['open'])));
            $tpl->setVariable('DONE', $this->e($this->doneText($r['done'])));
            $tpl->parseCurrentBlock();
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $tpl->get();
    }

    private function missingService(): MissingLetterData
    {
        return new MissingLetterData($this->dic->database(), $this->dic->resourceStorage());
    }

    /** @return list<array{class: string, last: string, first: string, company: string, email: string, recipient: string, open: list<string>, done: list<array{field: string, value: string}>}> */
    private function missing(): array
    {
        if ($this->missing === null) {
            try {
                $this->missing = $this->missingService()->report($this->gui->getEntry()->id);
            } catch (\Throwable $e) {
                $this->dic->logger()->root()->warning('xsa missing letter data: ' . $e->getMessage());
                $this->missing = [];
            }
        }
        return $this->missing;
    }

    /** Letters (recipients) with something still missing. */
    private function lettersMissing(): int
    {
        return count(array_unique(array_column(array_filter($this->missing(), static fn(array $r) => $r['open'] !== []), 'recipient')));
    }

    /** Grid like the trainer view: rows = times, columns = teams; company per cell, details on click. */
    private function grid(): string
    {
        $tpl = $this->plugin->getTemplate('tpl.timetable.html', true, true);
        $tpl->setVariable('CAPTION', $this->e($this->txt('view_book_table')));
        $tpl->setVariable('TIME_TITLE', $this->e($this->txt('view_col_time')));
        foreach ($this->teams as $number => $team) {
            $line = implode(' · ', array_filter([trim($team->room), implode(', ', TeamText::names($team))], 'strlen'));
            if ($line !== '') {
                $tpl->setCurrentBlock('head_line');
                $tpl->setVariable('LINE', $this->e($line));
                $tpl->setVariable('FULL', $this->e(implode(', ', $this->text->teachers($team))));
                $tpl->parseCurrentBlock();
            }
            $tpl->setCurrentBlock('head');
            $tpl->setVariable('TEAM', $this->e($this->text->shortLabel($team, $number)));
            $tpl->setVariable('COLOR', (string) (($number - 1) % 6));
            $tpl->parseCurrentBlock();
        }
        $modals = [];
        foreach ($this->rows() as $from => $row) {
            $cells = '';
            foreach ($this->teams as $number => $team) {
                $slot = $row['cells'][$team->id] ?? null;
                if ($slot === null) {
                    $cells .= '<td class="xsa-none">–</td>';
                    continue;
                }
                $b = $this->bookings()[$slot->objectId] ?? null;
                if ($b === null) {
                    $cells .= '<td class="xsa-info">' . $this->e($this->txt('view_overview_free')) . '</td>';
                    continue;
                }
                $modal = $this->ui->modal()->roundtrip(
                    $this->e($slot->from . '–' . $slot->to . ' · ' . $this->text->shortLabel($team, $number)),
                    $this->ui->listing()->descriptive($this->details($b))
                );
                $modals[] = $modal;
                $label = $b['company'] !== '' ? $b['company'] : $b['name'];
                $cells .= '<td class="xsa-booked">'
                    . $this->render($this->ui->button()->shy($this->e($label), '')->withOnClick($modal->getShowSignal()))
                    . '</td>';
            }
            $tpl->setCurrentBlock('row');
            $tpl->setVariable('ROW_CLASS', '');
            $tpl->setVariable('TIME', $this->e($from . '–' . $row['to']));
            $tpl->setVariable('CELLS', $cells);
            $tpl->parseCurrentBlock();
        }
        return $this->render($this->ui->panel()->standard($this->txt('staff_grid'), $this->ui->legacy(
            '<p>' . $this->e($this->txt('staff_grid_info')) . '</p>' . $tpl->get()
        ))) . $this->render($modals);
    }

    /** @return array<string, string> label => escaped value */
    private function details(array $b): array
    {
        return [
            $this->txt('tcd_field_company') => $this->e($b['company'] ?: '–'),
            $this->txt('staff_trainer') => $this->e($b['name'] ?: '–'),
            $this->txt('staff_contact') => $b['email'] !== '' ? $this->mailLink($b['email']) : '–',
            $this->txt('bookings_trainees') => $b['trainees'] !== [] ? implode('<br>', array_map([$this, 'e'], $b['trainees'])) : '–',
            $this->txt('staff_note') => $b['note'] !== '' ? nl2br($this->e($b['note'])) : '–',
        ];
    }

    // ---------------------------------------------------------------------
    // Export and print (write only, checked by the caller)
    // ---------------------------------------------------------------------

    public function execute(string $command): string
    {
        if (!$this->gui->mayWrite() || ($this->booking === null && !in_array($command, ['printMissing', 'saveMissingColumns'], true))) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->dic->ctrl()->redirect($this->gui, 'showEntry');
        }
        match ($command) {
            'exportPlanExcel' => $this->exportExcel(),
            'exportPlanCsv' => $this->exportCsv(),
            'printMissing' => $this->printMissing(),
            'saveMissingColumns' => $this->saveMissingColumns(),
            default => $this->printPlan(),
        };
        exit;
    }

    /** @return list<list<string>> header row and one row per appointment */
    private function exportRows(): array
    {
        $rows = [[
            $this->txt('tcd_team_name'), $this->txt('tcd_team_room'), $this->txt('tcd_team_teachers'), $this->txt('view_col_time'),
            $this->txt('tcd_field_company'), $this->txt('staff_trainer'), $this->txt('staff_contact'),
            $this->txt('bookings_trainees'), $this->txt('staff_note'),
        ]];
        foreach ($this->teams as $number => $team) {
            foreach ($this->slotsOf($team) as $slot) {
                $b = $this->bookings()[$slot->objectId] ?? null;
                $rows[] = [
                    $this->text->shortLabel($team, $number), trim($team->room), implode(', ', $this->text->teachers($team)),
                    $slot->from . '–' . $slot->to,
                    $b === null ? $this->txt('view_overview_free') : $b['company'],
                    $b['name'] ?? '', $b['email'] ?? '', implode(', ', $b['trainees'] ?? []), $b['note'] ?? '',
                ];
            }
        }
        return $rows;
    }

    private function exportExcel(): void
    {
        $excel = new \ilExcel();
        $excel->addSheet($this->txt('staff_grid'));
        foreach ($this->exportRows() as $r => $row) {
            foreach ($row as $c => $value) {
                $excel->setCell($r + 1, $c, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $excel->setBold('A1:' . $excel->getColumnCoord(8) . '1');
        $excel->sendToClient($this->fileName());
    }

    private function exportCsv(): void
    {
        $csv = new \ilCSVWriter();
        $csv->setSeparator(';');
        foreach ($this->exportRows() as $row) {
            foreach ($row as $value) {
                // no formulas in spreadsheet programs
                $csv->addColumn(preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value);
            }
            $csv->addRow();
        }
        \ilUtil::deliverData("\xEF\xBB\xBF" . $csv->getCSVString(), $this->fileName() . '.csv', 'text/csv');
    }

    /** Print view: door signs (two per A4 page) with room, teachers and the appointments. */
    private function printPlan(): void
    {
        $entry = $this->gui->getEntry();
        $tpl = $this->plugin->getTemplate('tpl.doorsigns.html', true, true);
        $tpl->setVariable('TITLE', $this->e($entry->title));
        $tpl->setVariable('HINT', $this->e($this->txt('staff_print_hint')));
        $date = $entry->eventDate !== null ? \ilDatePresentation::formatDate(new \ilDate($entry->eventDate, IL_CAL_DATE)) : '';
        foreach ($this->teams as $number => $team) {
            foreach ($this->slotsOf($team) as $slot) {
                $b = $this->bookings()[$slot->objectId] ?? null;
                $tpl->setCurrentBlock('slot');
                $tpl->setVariable('TIME', $this->e($slot->from . '–' . $slot->to));
                $tpl->setVariable('WHO', $this->e($b === null ? $this->txt('view_overview_free') : ($b['company'] ?: $b['name'])));
                $tpl->parseCurrentBlock();
            }
            $tpl->setCurrentBlock('team');
            $tpl->setVariable('TEAM', $this->e($this->text->shortLabel($team, $number)));
            $tpl->setVariable('ROOM', $this->e(trim($team->room) !== '' ? sprintf($this->txt('bks_desc_room'), trim($team->room)) : ''));
            $tpl->setVariable('TEACHERS', $this->e(implode(', ', $this->text->teachers($team))));
            $tpl->setVariable('DAY', $this->e($entry->title . ($date !== '' ? ' · ' . strip_tags($date) : '')));
            $tpl->setVariable('COL_TIME', $this->e($this->txt('view_col_time')));
            $tpl->setVariable('COL_WHO', $this->e($this->txt('tcd_field_company')));
            $tpl->parseCurrentBlock();
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $tpl->get();
    }

    private function fileName(): string
    {
        return (preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->gui->getEntry()->title) ?: 'plan') . '_' . date('Y-m-d');
    }

    // ---------------------------------------------------------------------
    // Data (read live)
    // ---------------------------------------------------------------------

    /** @return list<SlotObject> appointments of a team in time order */
    private function slotsOf(Team $team): array
    {
        $slots = array_values(array_filter($this->booking?->objects() ?? [], static fn(SlotObject $o) => $o->teamId === $team->id));
        usort($slots, static fn(SlotObject $a, SlotObject $b) => $a->from <=> $b->from);
        return $slots;
    }

    /** @return array<string, array{to: string, cells: array<int, SlotObject>}> */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->teams as $team) {
            foreach ($this->slotsOf($team) as $slot) {
                $rows[$slot->from]['to'] = $slot->to;
                $rows[$slot->from]['cells'][$team->id] = $slot;
            }
        }
        ksort($rows);
        return $rows;
    }

    /** @return array<int, array{user_id: int, company: string, name: string, email: string, trainees: list<string>, note: string}> */
    private function bookings(): array
    {
        if ($this->bookings !== null) {
            return $this->bookings;
        }
        $entryId = $this->gui->getEntry()->id;
        $sources = new SourceRepository($this->dic->database());
        $recipients = (new RecipientGrouper())->group($sources->getTrainees($entryId), $sources->getGroupColumn($entryId));
        $byEmail = TraineeFilter::byEmail($recipients);
        $bookedEmails = [];
        $this->bookings = [];
        foreach (BookingPool::get($this->setup->poolRefId)?->getReservations() ?? [] as $r) {
            $userId = $r['user_id'];
            $email = (string) \ilObjUser::_lookupEmail($userId);
            $key = TraineeFilter::key($email);
            $bookedEmails[$key] = true;
            $recipient = $byEmail[$key] ?? null;
            $company = $recipient?->get(F::COMPANY->value) ?? '';
            if ($company === '' && \ilObject::_exists($userId, false, 'usr')) {
                $company = trim((new \ilObjUser($userId))->getInstitution());
            }
            $trainees = BookingsGui::traineeLines($recipient);
            if ($trainees !== [] && $company !== '' && $trainees[0] === $company) {
                array_shift($trainees);
            }
            $this->bookings[$r['object_id']] = [
                'user_id' => $userId,
                'company' => $company,
                'name' => $this->text->name($userId),
                'email' => $email,
                'trainees' => $trainees,
                'note' => $r['message'] ?? '',
            ];
        }
        $this->without = array_values(array_filter(
            $recipients,
            static fn(Recipient $r) => $r->getEmail() === '' || !isset($bookedEmails[TraineeFilter::key($r->getEmail())])
        ));
        return $this->bookings;
    }

    /** @return list<Recipient> */
    private function without(): array
    {
        $this->bookings();
        return $this->without ?? [];
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function mailLink(string $email): string
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->e($email);
        }
        return $this->render($this->ui->link()->standard($this->e($email), 'mailto:' . $email));
    }

    private function link(string $command): string
    {
        return $this->dic->ctrl()->getLinkTarget($this->gui, $command);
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
