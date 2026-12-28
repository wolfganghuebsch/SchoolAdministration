<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Letters\XmlTemplate;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\InvitationState;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\Source;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\RecipientGrouper;

/**
 * State of the five steps of "Manage" (1. Date, 2. Data, 3. Access,
 * 4. Letter or e-mail, 5. Bookings): "✓" in the tab of every step that is
 * done, so it is visible on every page, and a line "Still missing: …" on
 * top of an open step, with a button if it is fixed on another page.
 */
final class StepStatus
{
    public const STEPS = [1, 2, 3, 4, 5];
    /** Command of each step (its main tab). */
    public const COMMANDS = [1 => 'settings', 2 => 'sources', 3 => 'bookingSetup', 4 => 'template', 5 => 'bookingOverview'];

    private \ILIAS\DI\Container $dic;
    /** @var array<int, array{done: bool, missing: list<string>, button: ?array{0: string, 1: string}, command: string}> */
    private array $cache = [];
    private ?bool $byMail = null;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
    }

    /**
     * Status line of a step (MessageBox), rendered: what is missing, with a
     * button unless it is fixed on this page ($page, its command). Nothing if
     * the step is done (the tab says so).
     */
    public function box(int $step, string $page): string
    {
        $ui = $this->dic->ui()->factory();
        // locked ("Als verschickt markieren"): this is the one message of steps 1-4
        $lock = $step <= 4 ? (new DayLock($this->dic->database()))->get($this->gui->getEntry()->id) : null;
        if ($lock !== null) {
            return $this->lockBox($lock['at']);
        }
        $s = $this->state($step);
        if ($s['done']) {
            return '';
        }
        // the page itself says it (empty state); step 1 and 3 have forms and need the line
        if ($s['command'] === $page && in_array($step, [2, 4], true)) {
            return '';
        }
        $box = $ui->messageBox()->info($this->e($this->txt('step_missing') . ' ' . implode(' ', $s['missing'])));
        if ($s['button'] !== null && $s['command'] !== $page) {
            $box = $box->withButtons([$ui->button()->standard($s['button'][0], $s['button'][1])]);
        }
        return $this->dic->ui()->renderer()->render($box);
    }

    /** The one message of a locked day, with "Versand annullieren …"; '' if the day is not locked. */
    public function lockBox(?int $lockedAt = null): string
    {
        $lockedAt ??= (new DayLock($this->dic->database()))->get($this->entryId())['at'] ?? null;
        if ($lockedAt === null) {
            return '';
        }
        $ui = $this->dic->ui()->factory();
        $box = $ui->messageBox()->info($this->e(sprintf($this->txt($this->byMail() ? 'lock_box_mail' : 'lock_box'), date('d.m.Y', $lockedAt))));
        if ($this->gui->mayWrite() && $this->gui->mayCommand('unlockDay')) {
            $box = $box->withButtons([$ui->button()->standard($this->txt('unlock_button'), $this->dic->ctrl()->getLinkTarget($this->gui, 'confirmUnlockDay'))]);
        }
        return $this->dic->ui()->renderer()->render($box);
    }

    /**
     * The one primary button at the end of step 1–4: "Go to <next step> ›"
     * (nothing is saved), optionally after a secondary button (e.g. "Back
     * to the files").
     */
    public function next(int $step, ?\ILIAS\UI\Component\Button\Button $secondary = null): string
    {
        $ui = $this->dic->ui();
        $f = $ui->factory();
        $buttons = [$f->button()->primary($this->nextLabel($step), $this->dic->ctrl()->getLinkTarget($this->gui, $this->command($step + 1)))];
        if ($secondary !== null) {
            $buttons[] = $secondary;
        }
        return '<p>' . implode(' ', array_map(static fn($b) => $ui->renderer()->render($b), $buttons)) . '</p>';
    }

    /** Step 4 "Template": "Go to the preview ›" (the next page of the same step). */
    public function toPreview(): string
    {
        $ui = $this->dic->ui();
        return '<p>' . $ui->renderer()->render($ui->factory()->button()->primary(
            $this->txt('step4_to_preview'),
            $this->dic->ctrl()->getLinkTarget($this->gui, 'letters')
        )) . '</p>';
    }

    /**
     * Step 1 can only be left with at least one team: without a team there
     * are no appointments.
     *
     * @param list<\SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team> $teams
     */
    public static function canLeaveStep1(array $teams): bool
    {
        return $teams !== [];
    }

    /** "Go to 2. Data ›" etc. */
    public function nextLabel(int $step): string
    {
        return sprintf($this->txt('step_next'), $this->title($step + 1));
    }

    /** "4. Letter" or "4. E-mail", as the day invites. */
    public function title(int $step): string
    {
        return $this->txt('step_' . $step . ($step === 4 && $this->byMail() ? '_mail' : ''));
    }

    /** Label of the tab: "✓ 1. Date" once the step is done. */
    public function label(int $step): string
    {
        return ($this->state($step)['done'] ? '✓ ' : '') . $this->title($step);
    }

    /** First page of a step. */
    public function command(int $step): string
    {
        return $step === 4 && $this->byMail() ? 'inviteText' : self::COMMANDS[$step];
    }

    /** Where the day opens: the first open step, else the bookings. */
    public function startCommand(): string
    {
        return $this->command(self::firstOpen(array_map(fn(int $step): bool => $this->state($step)['done'], array_combine(self::STEPS, self::STEPS))));
    }

    /** @param array<int, bool> $done step => done */
    public static function firstOpen(array $done): int
    {
        foreach (self::STEPS as $step) {
            if (!($done[$step] ?? false)) {
                return $step;
            }
        }
        return 5;
    }

    private function byMail(): bool
    {
        return $this->byMail ??= (new DaySettingsRepository($this->dic->database()))->get($this->entryId())->byMail();
    }

    /** @return array{done: bool, missing: list<string>, button: ?array{0: string, 1: string}, command: string} */
    public function state(int $step): array
    {
        if (!isset($this->cache[$step])) {
            try {
                $this->cache[$step] = match ($step) {
                    1 => $this->date(),
                    2 => $this->data(),
                    3 => $this->access(),
                    4 => $this->letter(),
                    default => $this->bookings(),
                };
            } catch (\Throwable $e) {
                $this->dic->logger()->root()->warning('xsa: step status ' . $step . ': ' . $e->getMessage());
                $this->cache[$step] = ['done' => false, 'missing' => [$this->txt('step_unknown')], 'button' => null, 'command' => ''];
            }
        }
        return $this->cache[$step];
    }

    private function date(): array
    {
        $missing = [];
        if ($this->gui->getEntry()->eventDate === null) {
            $missing[] = $this->txt('step1_no_date');
        }
        $teams = (new TeamRepository($this->dic->database()))->getByEntry($this->entryId());
        $staffed = array_filter($teams, static fn($t) => $t->userIds !== [] || $t->plainNames() !== []);
        if ($staffed === []) {
            $missing[] = $this->txt($teams === [] ? 'step1_no_team' : 'step1_no_teacher');
        }
        // no button: the date form and the teams are right below the status line
        return $this->result($missing, '', '');
    }

    private function data(): array
    {
        $db = $this->dic->database();
        // done as soon as there are students (hints are in "Lücken finden")
        $rows = array_map(static fn(Source $s): int => $s->rowCount, (new SourceRepository($db))->getByEntry($this->entryId()));
        return array_sum($rows) > 0
            ? $this->result([], '', '')
            : ['done' => false, 'missing' => [$this->txt('tcd_school_none')], 'button' => [$this->txt('tcd_school_upload'),
                \SchoolAdministration\School\Gui\ReturnTo::link($this->gui, 'classes_upload', 'sources')], 'command' => 'sources'];
    }

    private function access(): array
    {
        $db = $this->dic->database();
        $entry = $this->gui->getEntry();
        $service = new BookingSetupService(
            $this->dic,
            $entry,
            (new DaySettingsRepository($db))->get($entry->id),
            new BookingSetupRepository($db),
            new TeamRepository($db)
        );
        $setup = $service->setup();
        if (!$service->groupExists($setup) || !$service->poolExists($setup)) {
            return $this->result([$this->txt('step3_not_created')], $this->txt('step_to_access'), 'bookingSetup');
        }
        // new data read: the accounts are outdated until "Aktualisieren"
        if ($setup->usesAccounts() && \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::isOutdated($entry->id)) {
            return $this->result([$this->txt('step3_outdated')], $this->txt('step_to_access'), 'bookingSetup');
        }
        // times or teams changed since: the booking list still has the old appointments
        if (!DayLock::lockedQuietly($entry->id) && $service->slotsOutdated($setup)) {
            return $this->result([$this->txt('step3_slots')], $this->txt('step_to_access'), 'bookingSetup');
        }
        $without = $this->lettersWithoutAccess($setup->usesAccounts());
        return $without > 0
            ? $this->result([sprintf($this->txt('step3_without'), $without)], $this->txt('step_to_access'), 'bookingSetup')
            : $this->result([], '', '');
    }

    /** Letters (recipients) that have no account (accounts mode) or no code (code mode) yet. */
    private function lettersWithoutAccess(bool $accounts): int
    {
        $db = $this->dic->database();
        $sources = new SourceRepository($db);
        $recipients = (new RecipientGrouper())->group($sources->getTrainees($this->entryId()), $sources->getGroupColumn($this->entryId()));
        $have = $accounts
            ? (new AccountRepository($db))->accountsByKey($this->entryId())
            : (new RegistrationCodes($db))->codes($this->entryId());
        $count = 0;
        foreach (array_keys($recipients) as $key) {
            if (!isset($have[CodeSync::storedKey((string) $key)])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Done once the user confirmed "Mark as sent"; by e-mail also when
     * every company got its invitation (user decision 2026-12-25).
     */
    private function letter(): array
    {
        $db = $this->dic->database();
        if ((new DayLock($db))->isLocked($this->entryId())) {
            return $this->result([], '', '');
        }
        if ($this->byMail()) {
            [$sent, $total] = (new InvitationState($db))->invited($this->entryId());
            return InvitationState::allSent($sent, $total)
                ? $this->result([], '', '')
                : $this->result([sprintf($this->txt('step4_invited'), $sent, $total)], '', '');
        }
        $templates = new EntryTemplates($this->entryId(), $db, $this->dic->resourceStorage());
        $template = $templates->getSelected();
        if ($template === null || !$template['available']) {
            return $this->result([$this->txt('step4_no_template')], $this->txt('step_to_template'), 'template');
        }
        $names = (new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholders();
        $mapping = (new SourceRepository($db))->getPlaceholderMapping($this->entryId());
        $markers = [XmlTemplate::key(XmlTemplate::BLOCK_START), XmlTemplate::key(XmlTemplate::BLOCK_END)];
        $empty = [];
        foreach ($names as $name) {
            if (in_array(XmlTemplate::key($name), $markers, true) || Placeholders::canonical($name) !== null) {
                continue;
            }
            if (!in_array($mapping->resolve($name)['status'], [PlaceholderMapping::SAVED, PlaceholderMapping::EXACT], true)) {
                $empty[] = '«' . $name . '»';
            }
        }
        return $empty === []
            ? $this->result([$this->txt('step4_not_sent')], '', '')
            : $this->result([sprintf($this->txt('step4_empty'), implode(', ', $empty))], $this->txt('step_to_mapping'), 'mapping');
    }

    private function bookings(): array
    {
        $counts = (new BookingsGui($this->gui, $this->plugin))->companyCounts();
        return [
            'done' => $counts['total'] > 0 && $counts['booked'] >= $counts['total'],
            'missing' => [sprintf($this->txt('step5_count'), $counts['booked'], $counts['total'])],
            'button' => null,
            'command' => '',
        ];
    }

    /** @param list<string> $missing */
    private function result(array $missing, string $label, string $command): array
    {
        return [
            'done' => $missing === [],
            'missing' => $missing,
            'button' => $missing === [] || $command === '' ? null : [$label, $this->dic->ctrl()->getLinkTarget($this->gui, $command)],
            'command' => $command,
        ];
    }

    private function entryId(): int
    {
        return $this->gui->getEntry()->id;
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
