<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Modules\Grades\Data\ScaleRepository;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\CardProperties;
use SchoolAdministration\Module\EntryCommandGate;
use SchoolAdministration\Module\CreationGate;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\Grades\Data\GradeQuery;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\School\SchoolAccess;

/**
 * Module "Notenabfrage": a class teacher asks her colleagues for grades of
 * her class (CLAUDE.md, user decision 2026-12-15). One entry = one query.
 * Access: the creator, the invited teachers and the school management
 * (on top of "write"); only the creator and the management set it up.
 */
final class GradesModule implements ModuleInterface, ModuleConfigProvider, ProtectedEntries, CreationGate, EntryCommandGate, CardProperties, \SchoolAdministration\Module\DemoFilling, \SchoolAdministration\Module\OverviewSource
{
    public const ID = 'grades';

    /** Commands of invited teachers; everything else is for the creator and the management. */
    private const MEMBER_COMMANDS = ['grdShow', 'grdSave', 'grdOverview', 'grdExport'];

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    /** A new query; the class teacher chooses a template in it (no default, user decision 2026-12-16). */
    public static function newQuery(\ilDBInterface $db, int $entryId, int $userId): GradeQuery
    {
        // the kind is chosen on the first page of "Einrichten" (no columns yet)
        $query = new GradeQuery($entryId, $userId, '', Data\GradeTemplate::KIND_ASSESS);
        // the grade scale of the class's Bildungsgang is proposed, else none: any entry, no mean (user decisions 2026-12-16)
        $query->useScale = false;
        $query->scale = [];
        $objId = (new \SchoolAdministration\Hub\EntryRepository($db))->objIdOf($entryId);
        $track = $objId > 0 ? \ilObjSchoolAdministration::lookupSchoolFormId($objId) : 0;
        $scaleId = $track > 0 ? (new \SchoolAdministration\Modules\Absent\Data\SchoolFormRepository($db))->scaleId($track) : 0;
        $scale = $scaleId > 0 ? (new ScaleRepository($db))->get($scaleId) : null;
        if ($scale !== null && $scale->grades !== []) {
            $query->scale = $scale->grades;
            $query->useScale = true;
        }
        // "Noten eintragen bis" is always a date the class teacher enters (no default)
        $query->deadline = null;
        (new QueryRepository($db))->save($query);
        return $query;
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_grades';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_grades_info';
    }

    public function hasDate(): bool
    {
        return false;
    }

    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        global $DIC;
        Data\GradeDefaults::ensure($DIC->database(), $plugin);
        return array_values(array_filter([
            new Config\GeneralTab($gui, $plugin),
            new Config\TextsTab($gui, $plugin),
        ]));
    }

    /**
     * Class teachers and the school management create queries (while the
     * Kollegium is empty everybody with "write", as before).
     */
    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return \SchoolAdministration\School\Staff::mayDoAll($objId, $refId, $userId);
    }

    public function mayRunCommand(Entry $entry, int $userId, string $command): bool
    {
        return in_array($command, self::MEMBER_COMMANDS, true) || $this->isOwner($entry, $userId);
    }

    public function getBackendTabs(): array
    {
        return [
            new ModuleTab('grades', 'grd_tab_grades', 'grdShow'),
            new ModuleTab('overview', 'grd_tab_overview', 'grdOverview'),
            ModuleTab::withSubTabs(
                'setup',
                'grd_tab_setup',
                new ModuleTab('columns', 'grd_tab_columns', 'grdSetup'),
                new ModuleTab('teachers', 'grd_tab_teachers', 'grdTeachers'),
            ),
        ];
    }

    /** Not used: a query opens with its first tab "Noten" (see ProtectedEntries). */
    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new Gui\GridGui($gui, $this->plugin))->execute('grdShow');
    }

    public function getViewCommands(): array
    {
        return [];
    }

    public function executeViewCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        return $this->renderView($gui);
    }

    public function getActiveTabId(string $command): string
    {
        return match (true) {
            in_array($command, ['grdOverview', 'grdExport', 'grdRemind'], true) => 'overview',
            in_array($command, Gui\GridGui::COMMANDS, true) => 'grades',
            default => 'setup',
        };
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return match (true) {
            in_array($command, ['grdTeachers', 'grdTeachersSave', 'grdInvite'], true) => 'teachers',
            in_array($command, Gui\SetupGui::COMMANDS, true) => 'columns',
            default => null,
        };
    }

    /** For who manages the query; her own missing grades after an invitation are a line of their own (CalendarSources). */
    public function openSteps(Entry $entry, int $userId): array
    {
        global $DIC;
        $repo = new QueryRepository($DIC->database());
        $query = $repo->get($entry->id);
        if ($query === null || !$this->isOwner($entry, $userId)) {
            return [];
        }
        $steps = [];
        $date = (string) ($query->deadline ?? '');
        $invited = $repo->invited($entry->id);
        $open = QueryRepository::openFor($userId, $query->createdBy, $invited, $repo->missingByMember($query));
        if ($invited === []) {
            $steps[] = ['date' => $date, 'text' => $this->plugin->txt('ov_grd_nobody'), 'until' => true];
        }
        foreach (['not_invited', 'own', 'others'] as $kind) {
            if ($open[$kind] > 0) {
                $steps[] = ['date' => $date, 'text' => sprintf($this->plugin->txt('ov_grd_' . $kind), $open[$kind]), 'until' => true];
            }
        }
        return $steps;
    }

    /** "Noten eintragen bis" is a deadline: it is in "Jetzt zu tun". */
    public function overviewDates(Entry $entry): array
    {
        return [];
    }

    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        return false;
    }

    private function isOwner(Entry $entry, int $userId): bool
    {
        global $DIC;
        $query = (new QueryRepository($DIC->database()))->get($entry->id);
        if ($query !== null && $query->createdBy === $userId) {
            return true;
        }
        foreach (\ilObject::_getAllReferences($entry->objId) as $refId) {
            if (\SchoolAdministration\School\Staff::isLead($entry->objId, (int) $refId, $userId)) {
                return true;
            }
        }
        return false;
    }

    public function mayAccess(Entry $entry, int $userId): bool
    {
        global $DIC;
        return $this->isOwner($entry, $userId)
            || isset((new QueryRepository($DIC->database()))->members($entry->id)[$userId]);
    }

    public function mayDelete(Entry $entry, int $userId): bool
    {
        return $this->isOwner($entry, $userId);
    }

    public function entryCreated(Entry $entry, int $userId): void
    {
        global $DIC;
        self::newQuery($DIC->database(), $entry->id, $userId);
    }

    /** Demo: kind "Fächer", four subjects of the user, grades 1–6, about half entered; nobody invited. */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        $repo = new QueryRepository($db);
        $query = $repo->get($entry->id) ?? self::newQuery($db, $entry->id, $userId);
        $query->kind = Data\GradeTemplate::KIND_SUBJECTS;
        $query->columns = [];
        foreach (['demo_subject_german', 'demo_subject_math', 'demo_subject_english', 'demo_subject_sports'] as $i => $key) {
            $query->columns[] = ['id' => $i + 1, 'title' => $this->plugin->txt($key), 'weight' => 1.0, 'usr' => $userId];
        }
        if ($query->scale === []) {
            $query->scale = array_map(static fn(int $g): array => [(string) $g, (float) $g], range(1, 6));
            $query->useScale = true;
        }
        $query->deadline = date('Y-m-d', strtotime('+10 days'));
        $repo->save($query);
        $repo->saveMembers($entry->id, $query->membersFromColumns());
        StudentSync::run($db, $entry->objId, $entry->id);
        $labels = array_map(static fn(array $g): string => (string) $g[0], $query->scale);
        foreach ($repo->students($entry->id) as $i => $s) {
            foreach ([1, 2] as $col) {
                // one grade per cell: no teacher is stored in the kind "Fächer" (GradeAccess::valueUser())
                $repo->setValue($entry->id, $s['id'], $col, 0, $labels[($i * 3 + $col) % min(4, count($labels))]);
            }
        }
    }

    public function cardProperties(Entry $entry): array
    {
        global $DIC;
        $query = (new QueryRepository($DIC->database()))->get($entry->id);
        $props = [];
        if ($query !== null && $query->classTitle !== '') {
            $props[$this->plugin->txt('grd_card_class')] = $query->classTitle;
        }
        if ($query?->deadline !== null) {
            $props[$this->plugin->txt('grd_q_deadline')] = date('d.m.Y', (int) strtotime($query->deadline));
        }
        return $props;
    }

    public function getStatus(Entry $entry): string
    {
        global $DIC;
        return sprintf($this->plugin->txt('grd_status'), count((new QueryRepository($DIC->database()))->students($entry->id)));
    }

    public function getDeletionSummary(Entry $entry): array
    {
        global $DIC;
        $repo = new QueryRepository($DIC->database());
        $grades = 0;
        foreach ($repo->values($entry->id) as $byColumn) {
            foreach ($byColumn as $byUser) {
                $grades += count($byUser);
            }
        }
        return $grades > 0 ? [sprintf($this->plugin->txt('grd_del_grades'), $grades)] : [];
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        global $DIC;
        (new QueryRepository($DIC->database()))->delete($entry->id);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        return false;
    }

    /** A copy keeps columns, scale and options, never students, teachers or grades; the copying user is its creator. */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        global $DIC;
        $repo = new QueryRepository($DIC->database());
        $source = $repo->get($from->id);
        $copy = self::newQuery($DIC->database(), $to->id, (int) $DIC->user()->getId());
        if ($source !== null) {
            $copy->kind = $source->kind;
            $copy->scale = $source->scale;
            $copy->columns = $source->columns;
            $copy->othersVisible = $source->othersVisible;
            $copy->mean = $source->mean;
            $copy->weighted = $source->weighted;
            $repo->save($copy);
        }
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        $page = in_array($command, Gui\SetupGui::COMMANDS, true)
            ? new Gui\SetupGui($gui, $this->plugin)
            : new Gui\GridGui($gui, $this->plugin);
        return $page->execute($command);
    }
}
