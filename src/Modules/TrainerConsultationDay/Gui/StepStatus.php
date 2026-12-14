<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use ILIAS\UI\Component\Listing\Workflow\Step;
use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Letters\XmlTemplate;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlausibilityService;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\RecipientGrouper;

/**
 * State of the five steps of "Manage" (1. Date, 2. Data, 3. Access,
 * 4. Letter, 5. Bookings): a status line on top of each step ("✓ done" or
 * "Still missing: …" with a button to the right place) and the checklist
 * of all steps on step 1 (core Workflow listing).
 */
final class StepStatus
{
    public const STEPS = [1, 2, 3, 4, 5];
    /** Command of each step (its main tab). */
    public const COMMANDS = [1 => 'settings', 2 => 'sources', 3 => 'bookingSetup', 4 => 'template', 5 => 'bookingOverview'];

    private \ILIAS\DI\Container $dic;
    /** @var array<int, array{done: bool, missing: list<string>, button: ?array{0: string, 1: string}, command: string}> */
    private array $cache = [];

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
    }

    /**
     * Status line of a step (MessageBox), rendered. $page is the command of
     * the page it is shown on: what is missing there is shown by the page
     * itself (empty state, panel), so the line only appears when it points
     * somewhere else, or as "✓ done".
     */
    public function box(int $step, string $page): string
    {
        $ui = $this->dic->ui()->factory();
        // locked ("Briefe sind versendet"): this is the one message of steps 1-4
        $lock = $step <= 4 ? (new \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock($this->dic->database()))->get($this->gui->getEntry()->id) : null;
        if ($lock !== null) {
            return $this->dic->ui()->renderer()->render($ui->messageBox()->info($this->e(sprintf($this->txt('lock_box'), date('d.m.Y', $lock['at'])))));
        }
        $s = $this->state($step);
        if ($s['done']) {
            return $this->dic->ui()->renderer()->render($ui->messageBox()->success($this->e($this->txt('step_done'))));
        }
        if ($s['button'] === null || $s['command'] === $page) {
            return '';
        }
        $box = $ui->messageBox()->info($this->e($this->txt('step_missing') . ' ' . implode(' ', $s['missing'])));
        if ($s['button'] !== null) {
            $box = $box->withButtons([$ui->button()->standard($s['button'][0], $s['button'][1])]);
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
        $buttons = [$f->button()->primary($this->nextLabel($step), $this->dic->ctrl()->getLinkTarget($this->gui, self::COMMANDS[$step + 1]))];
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
        return sprintf($this->txt('step_next'), $this->txt('step_' . ($step + 1)));
    }

    /** Checklist of the five steps (core Workflow, linear), each with a link. */
    public function checklist(): string
    {
        $f = $this->dic->ui()->factory()->listing()->workflow();
        $ctrl = $this->dic->ctrl();
        $steps = [];
        $active = 0;
        foreach (self::STEPS as $i => $step) {
            $s = $this->state($step);
            $done = $s['done'];
            $description = $step === 5 ? implode(' ', $s['missing']) : ($done ? $this->txt('step_done') : implode(' ', $s['missing']));
            $steps[] = $f->step($this->txt('step_' . $step), $description, $ctrl->getLinkTarget($this->gui, self::COMMANDS[$step]))
                ->withStatus($done ? Step::SUCCESSFULLY : Step::NOT_STARTED);
            if ($done && $active === $i) {
                $active = min($i + 1, count(self::STEPS) - 1);
            }
        }
        return $this->dic->ui()->renderer()->render($f->linear($this->txt('step_checklist'), $steps)->withActive($active));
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
        if ((new SourceRepository($db))->getByEntry($this->entryId()) === []) {
            return $this->result([$this->txt('step2_no_file')], $this->txt('step_to_upload'), 'sources');
        }
        $service = new PlausibilityService($db, $this->dic->resourceStorage());
        $service->ensureChecked($this->entryId());
        $state = $service->state($this->entryId());
        // open problems never block a step
        if ($state['unchecked'] === 0) {
            return $this->result([], '', '');
        }
        $missing = [];
        if ($state['unchecked'] > 0) {
            $missing[] = sprintf($this->txt('step2_unchecked'), $state['unchecked']);
        }
        $this->dic->ctrl()->setParameter($this->gui, ReviewGui::PARAM_SOURCE, $state['first']);
        $link = $this->dic->ctrl()->getLinkTarget($this->gui, 'findings');
        $this->dic->ctrl()->setParameter($this->gui, ReviewGui::PARAM_SOURCE, null);
        return ['done' => false, 'missing' => $missing, 'button' => [$this->txt('step_to_check'), $link], 'command' => 'findings'];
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

    private function letter(): array
    {
        $db = $this->dic->database();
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
            ? $this->result([], '', '')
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
