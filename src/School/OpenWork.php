<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use ILIAS\UI\Component\Symbol\Icon\Standard;
use SchoolAdministration\Calendar\CalendarItem;
use SchoolAdministration\Calendar\CalendarSources;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryVisibility;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\OverviewSource;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradesModule;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\Modules\Submissions\Data\Column;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\GuestDays;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;
use SchoolAdministration\School\Gui\EventsTab;

/**
 * What one teacher still has to do in one class, and the dates of its
 * modules: "Jetzt zu tun" and "Nächste Termine" of the tab "Übersicht", and
 * the tab "Zu erledigen" of the page "To-dos". Only what concerns this
 * person: polls, missing grades, open Klassengeschäfte, the open steps of the
 * modules (OverviewSource), ILIAS accounts to check. Only counts and dates,
 * never a student's name. The pages make the links from kind and id.
 *
 * @phpstan-type Step array{date: string, until: bool, icon: string, title: string, detail: string, kind: string, id: int}
 * @phpstan-type Date array{date: string, title: string, time: string, about: string, kind: string, id: int}
 */
final class OpenWork
{
    /** Kinds: what the id of a row is */
    public const ENTRY = 'entry';
    public const DAY = 'day';
    public const POLL = 'poll';
    public const ACCOUNTS = 'accounts';

    /** core icon per module */
    private const ICONS = [
        TrainerConsultationDayModule::ID => Standard::GRP,
        SubmissionsModule::ID => Standard::TASK,
        GradesModule::ID => Standard::SVY,
        AbsentModule::ID => Standard::EXC,
        PromoRiskModule::ID => Standard::NOTA,
        ClassBookModule::ID => Standard::BLOG,
    ];

    /** @var array{0: list<Step>, 1: list<Date>}|null */
    private ?array $modules = null;

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilPlugin $plugin,
        private readonly int $objId,
        private readonly int $refId,
        private readonly int $userId
    ) {
    }

    /** @return list<Step> by date, those without a date last */
    public function steps(): array
    {
        $rows = [...$this->ownSteps(), ...$this->submissions(), ...$this->modules()[0]];
        $accounts = $this->accountsToCheck();
        if ($accounts > 0) {
            $rows[] = self::step('', false, Standard::USR, $this->txt('acc_box_button'), sprintf($this->txt('ov_acc_open'), $accounts), self::ACCOUNTS, 0);
        }
        usort($rows, static fn(array $a, array $b): int => [$a['date'] === '', $a['date']] <=> [$b['date'] === '', $b['date']]);
        return $rows;
    }

    /** @return list<Date> from today on, of the modules only */
    public function dates(): array
    {
        return $this->modules()[1];
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** @return Step */
    private static function step(string $date, bool $until, string $icon, string $title, string $detail, string $kind, int $id): array
    {
        return ['date' => $date, 'until' => $until, 'icon' => $icon, 'title' => $title, 'detail' => $detail, 'kind' => $kind, 'id' => $id];
    }

    private function mayManage(): bool
    {
        return EventsTab::mayManage($this->refId, $this->objId, $this->userId);
    }

    /**
     * What the modules report for the entries this person sees in the tab
     * "Inhalt" (user decision 2026-12-26), whoever is in the Kollegium.
     *
     * @return array{0: list<Step>, 1: list<Date>}
     */
    private function modules(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }
        global $DIC;
        $write = $DIC->access()->checkAccessOfUser($this->userId, 'write', '', $this->refId);
        $entries = EntryVisibility::filter((new EntryRepository($this->db))->getByObject($this->objId), $write, $this->userId, $this->plugin);
        $today = date('Y-m-d');
        $steps = [];
        $dates = [];
        foreach ($entries as $entry) {
            $module = ModuleRegistry::get($entry->module, $this->plugin);
            if (!$module instanceof OverviewSource || !ModuleRegistry::isEnabled($entry->module)) {
                continue;
            }
            try {
                $name = $this->txt($module->getTitleLangKey());
                foreach ($module->openSteps($entry, $this->userId) as $s) {
                    $steps[] = self::step($s['date'], $s['until'] ?? false, self::ICONS[$entry->module] ?? Standard::TASK, $entry->title, $name . ' · ' . $s['text'], self::ENTRY, $entry->id);
                }
                foreach ($module->overviewDates($entry) as $d) {
                    if ($d['date'] >= $today) {
                        $dates[] = ['date' => $d['date'], 'title' => $d['title'], 'time' => $d['time'], 'about' => $name, 'kind' => self::ENTRY, 'id' => $entry->id];
                    }
                }
            } catch (\Throwable $e) {
                // the overview never breaks because of one entry
                $DIC->logger()->root()->warning('xsa: overview of entry ' . $entry->id . ': ' . $e->getMessage());
            }
        }
        // consultation days of other classes: to agree, or taking part (user decision 2026-12-26)
        $module = ModuleRegistry::get(TrainerConsultationDayModule::ID, $this->plugin);
        foreach (GuestDays::upcoming($this->db, $this->objId) as $day) {
            $entry = $day['entry'];
            $host = sprintf($this->txt('tcd_guest_by'), \ilObjSchoolAdministration::lookupClassTitle($entry->objId));
            if ($day['state'] === DayClasses::ASKED) {
                if ($this->mayManage()) {
                    $steps[] = self::step((string) $entry->eventDate, false, self::ICONS[TrainerConsultationDayModule::ID], $entry->title, $this->txt('tcd_guest_todo') . ' · ' . $host, self::DAY, $entry->id);
                }
            } elseif ($entry->eventDate !== null) {
                $dates[] = ['date' => $entry->eventDate, 'title' => $entry->title, 'time' => '', 'about' => $this->txt($module->getTitleLangKey()) . ' · ' . $host, 'kind' => self::DAY, 'id' => $entry->id];
            }
        }
        return $this->modules = [$steps, $dates];
    }

    /** @return list<Step> polls to vote in and grades to enter, named like the rows of the modules */
    private function ownSteps(): array
    {
        $rows = [];
        try {
            foreach ((new CalendarSources($this->db, $this->plugin))->collect($this->objId, false) as $item) {
                // the modules tell their own dates and open steps; from the calendar only what the person has to enter or vote
                if ($item->usrId === $this->userId && !preg_match('/^(tcd|pr|abst|absr):/', $item->key)) {
                    $rows[] = $this->ownStep($item);
                }
            }
        } catch (\Throwable) {
            // the overview never breaks because of one module
        }
        return $rows;
    }

    /** @return Step */
    private function ownStep(CalendarItem $item): array
    {
        [$kind, $id] = explode(':', $item->key) + [1 => '0'];
        if ($kind === 'poll') {
            $title = (new PollRepository($this->db))->get((int) $id, $this->objId)?->question ?? $item->title;
            return self::step($item->date, true, Standard::POLL, $title, $this->txt('ov_poll') . ' · ' . $this->txt('ov_poll_open'), self::POLL, (int) $id);
        }
        if ($kind === 'grd') {
            $repo = new QueryRepository($this->db);
            $query = $repo->get($item->entryId);
            $missing = $query === null ? 0 : array_sum($repo->missingByMember($query)[$this->userId] ?? []);
            $title = (new EntryRepository($this->db))->get($item->entryId, $this->objId)?->title ?? $item->title;
            return self::step($item->date, true, self::ICONS[GradesModule::ID], $title, $this->txt('mod_grades') . ' · ' . sprintf($this->txt('ov_grd_own'), $missing), self::ENTRY, $item->entryId);
        }
        return self::step($item->date, true, self::ICONS[SubmissionsModule::ID], $item->title, $this->txt('mod_submissions'), $item->entryId > 0 ? self::ENTRY : '', $item->entryId);
    }

    /** @return list<Step> Klassengeschäfte with open students, for who ticks them */
    private function submissions(): array
    {
        $repo = new SubmissionRepository($this->db);
        $manage = $this->mayManage();
        $students = null;
        $rows = [];
        foreach ((new EntryRepository($this->db))->getByObject($this->objId) as $entry) {
            if ($entry->module !== SubmissionsModule::ID || !$entry->online || !ModuleRegistry::isEnabled($entry->module)) {
                continue;
            }
            $s = $repo->get($entry->id);
            // only announced ones (a draft is nobody's to do yet)
            if ($s === null || $s->sent === 0 || (!$manage && $s->createdBy !== $this->userId)) {
                continue;
            }
            $students ??= (new RecordEditor($this->db, $this->objId, $this->userId))->students();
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
                $rows[] = self::step((string) ($s->deadline ?? ''), true, self::ICONS[SubmissionsModule::ID], $entry->title, $this->txt('mod_submissions') . ' · ' . implode(', ', $parts), self::ENTRY, $entry->id);
            }
        }
        return $rows;
    }

    private function accountsToCheck(): int
    {
        if (!$this->mayManage()) {
            return 0;
        }
        $links = new AccountLinks($this->db, $this->objId);
        return $links->sources() === [] ? 0 : count($links->openKeys());
    }
}
