<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent;

use SchoolAdministration\Config\Gui\LetterTemplatesTab;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\CardProperties;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\Absent\Data\ClassRepository;
use SchoolAdministration\Modules\Absent\Data\StudentRepository;

/**
 * Module "Brief schreiben" (until 1.7.181 "Absentismus"; user decision
 * 2026-12-27): one letter for one student: the free letter of the class
 * teacher, the letters about unexcused absences (Schulversäumnis) with
 * their procedure, the way to the blue letter. One entry is one class: steps 1. Klasse, 2. Daten,
 * 3. Zugriff and the class overview; warnings and cases follow
 * (docs/ABSENT_PLAN.md). Off by default (ModuleRegistry::DEFAULT_OFF).
 * Sensitive: only creator and access list see a class (ProtectedEntries).
 */
final class AbsentModule implements ModuleInterface, ModuleConfigProvider, ProtectedEntries, CardProperties, \SchoolAdministration\Module\CreationGate, \SchoolAdministration\Module\DemoFilling, \SchoolAdministration\Module\OverviewSource
{
    /** Classes are created by class teachers and the school management (everybody with "write" while the Kollegium is empty). */
    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return \SchoolAdministration\School\Staff::mayDoAll($objId, $refId, $userId);
    }

    public const ID = 'absent';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_absent';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_absent_info';
    }

    public function hasDate(): bool
    {
        return false;
    }

    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\GeneralTab($gui, $plugin),
            new Config\FormsTab($gui, $plugin),
            new LetterTemplatesTab($gui, $plugin, self::ID, false, fn(): array => $this->templateUsage()),
            new Config\TextsTab($gui, $plugin),
            new Config\ContactsTab($gui, $plugin),
            new Config\AccessTab($gui, $plugin),
        ];
    }

    public function getBackendTabs(): array
    {
        return [
            // start page: "Brief schreiben für …" and the running procedures
            new ModuleTab('cases', 'abs_tab_cases', 'absCases'),
            new ModuleTab('students', 'abs_tab_students', 'absData'),
            // id "settings": replaces the general settings tab of the entry (title = class name)
            ModuleTab::withSubTabs(
                'settings',
                'abs_tab_settings',
                new ModuleTab('class', 'abs_tab_class', 'absClass'),
                new ModuleTab('access', 'abs_tab_access', 'absAccess'),
                new ModuleTab('reminders', 'abs_my_section', 'absReminders'),
                new ModuleTab('columns', 'abs_columns', 'absColumns'),
            ),
        ];
    }

    public function cardProperties(Entry $entry): array
    {
        global $DIC;
        $open = count((new Procedure\ProcedureRepository($DIC->database()))->running($entry->id));
        return [$this->plugin->txt('abs_card_open') => (string) $open];
    }

    /** Not used: a class opens with its first tab "Verfahren" (see ProtectedEntries). */
    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new Gui\CasesGui($gui, $this->plugin))->execute('absCases');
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
            in_array($command, Gui\CasesGui::COMMANDS, true), Gui\WriteGui::handles($command) => 'cases',
            in_array($command, ['absColumns', 'absColumnsSave'], true) => 'settings',
            in_array($command, Gui\DataGui::COMMANDS, true) => 'students',
            default => 'settings',
        };
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return match (true) {
            in_array($command, Gui\AccessGui::ADVANCED, true) => 'reminders',
            in_array($command, Gui\AccessGui::COMMANDS, true) => 'access',
            in_array($command, ['absColumns', 'absColumnsSave'], true) => 'columns',
            default => 'class',
        };
    }

    /** No reader view: classes are only for the teachers with access. */
    /** The same as the group "Jetzt zu tun" of the class, as numbers; plus the follow-ups. */
    public function openSteps(Entry $entry, int $userId): array
    {
        global $DIC;
        $db = $DIC->database();
        $procedures = new Procedure\ProcedureRepository($db);
        $stages = new Data\StageRepository($db);
        $running = $procedures->running($entry->id);
        $open = array_values(array_filter($running, static fn(Procedure\Procedure $p): bool => $p->status === Procedure\Procedure::OPEN));
        $counts = Procedure\ReminderCounter::openSteps(
            array_map(static fn(Procedure\Procedure $p): array => $procedures->letters($p), $open),
            new \DateTimeImmutable('today'),
            (new Config\AbsentSettings())->nextDays(),
            static fn(int $id): int => $stages->get($id)?->nextDays ?? 0
        );
        $steps = [];
        // vocational school: no steps, only a further letter to the company
        $next = \SchoolAdministration\School\FullTime::isFullTime($db, $entry->objId) ? 'ov_abs_next' : 'ov_abs_further';
        foreach (['draft' => 'ov_letters_open', 'next' => $next] as $kind => $key) {
            if ($counts[$kind] > 0) {
                $steps[] = ['date' => '', 'text' => sprintf($this->plugin->txt($key), $counts[$kind])];
            }
        }
        foreach ($running as $p) {
            $day = $p->resubmitDay();
            if ($day !== null) {
                $steps[] = ['date' => $day->format('Y-m-d'), 'text' => $this->plugin->txt('ov_abs_resubmit')];
            }
        }
        return $steps;
    }

    /** Planned talks, never with a name. */
    public function overviewDates(Entry $entry): array
    {
        global $DIC;
        $procedures = new Procedure\ProcedureRepository($DIC->database());
        $dates = [];
        foreach ($procedures->running($entry->id) as $p) {
            foreach ($procedures->letters($p) as $step) {
                if ($step->kind === 'talk' && $step->letterDate !== '') {
                    $dates[] = [
                        'date' => $step->letterDay()->format('Y-m-d'),
                        'time' => $step->time,
                        'title' => sprintf($this->plugin->txt('ov_talk'), \ilObjSchoolAdministration::lookupClassTitle($entry->objId)),
                    ];
                }
            }
        }
        return $dates;
    }

    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        return false;
    }

    public function mayAccess(Entry $entry, int $userId): bool
    {
        global $DIC;
        return (new ClassAccess(new ClassRepository($DIC->database()), $DIC->rbac()->review()))->mayAccess($entry->id, $userId);
    }

    /** Deleting a class: the creator and the roles that see all classes (user decision 2026-12-15). */
    public function mayDelete(Entry $entry, int $userId): bool
    {
        global $DIC;
        return (new ClassAccess(new ClassRepository($DIC->database()), $DIC->rbac()->review()))->mayManage($entry->id, $userId);
    }

    public function entryCreated(Entry $entry, int $userId): void
    {
        global $DIC;
        $classes = new ClassRepository($DIC->database());
        $classes->getOrCreate($entry->id, $userId);
        // the creator is on the access list with the default reminders
        $classes->setAccess($entry->id, $userId);
    }

    /**
     * Demo: one running procedure of a minor: a draft of the first letter
     * step of the Bildungsgang, else (no letter step set up) a note.
     */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        StudentSync::run($db, $entry->objId, $entry->id, $userId);
        $class = StudentSync::schoolClass($db, $entry->objId, $entry->id, $userId);
        $map = StudentSync::columnMap($db, $entry->objId, $entry->id, $class);
        $today = new \DateTimeImmutable('today');
        $student = null;
        foreach ((new StudentRepository($db))->byClass($entry->id, $map) as $s) {
            if ($s->isMinorOn($today) === true) {
                $student = $s;
                break;
            }
        }
        if ($student === null) {
            return;
        }
        $procedures = new Procedure\ProcedureRepository($db);
        $case = $procedures->create($entry->id, $student->id, $userId);
        $stage = null;
        if ($class->formId > 0) {
            foreach ((new Data\StageRepository($db))->forForm($class->formId, Data\Stage::MINOR) as $st) {
                if ($st->isLetter()) {
                    $stage = $st;
                    break;
                }
            }
        }
        if ($stage !== null) {
            $letter = new Procedure\ProcedureLetter(0, $case->id, $stage->id, $stage->group, $stage->position, $stage->title);
            $letter->letterDate = $today->format('Y-m-d');
            // school days, whatever day it is today: Monday, a week later Tuesday and Wednesday
            $monday = $today->modify('monday this week')->modify('-14 days');
            $letter->absences = implode(', ', array_map(static fn(int $n): string => $monday->modify('+' . $n . ' days')->format('d.m.Y'), [0, 8, 9]));
            $procedures->saveLetter($letter, $userId);
        } else {
            $note = new Procedure\ProcedureLetter(0, $case->id, 0, Data\Stage::MINOR, 0, $this->plugin->txt('demo_abs_note_title'), Procedure\ProcedureLetter::SENT, kind: Procedure\ProcedureLetter::KIND_NOTE);
            $note->letterDate = $today->format('Y-m-d');
            $note->sentDate = $note->letterDate;
            $note->time = date('H:i');
            $note->note = $this->plugin->txt('demo_abs_note');
            $procedures->saveLetter($note, $userId);
        }
        (new ClassRepository($db))->touch($entry->id);
    }

    public function getStatus(Entry $entry): string
    {
        global $DIC;
        return sprintf($this->plugin->txt('abs_overview_count'), (new StudentRepository($DIC->database()))->count($entry->id));
    }

    public function getDeletionSummary(Entry $entry): array
    {
        global $DIC;
        $count = count((new StudentRepository($DIC->database()))->keys($entry->id));
        $cases = count((new Procedure\ProcedureRepository($DIC->database()))->byClass($entry->id));
        return array_merge(
            $count > 0 ? [sprintf($this->plugin->txt('abs_del_students'), $count)] : [],
            $cases > 0 ? [sprintf($this->plugin->txt('abs_del_cases'), $cases)] : []
        );
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        global $DIC;
        // files first: they are found through the procedures of the class
        (new Procedure\AttachmentRepository($DIC->database(), $DIC->resourceStorage()))->deleteForClass($entry->id);
        (new Procedure\ProcedureRepository($DIC->database()))->deleteClass($entry->id);
        $DIC->database()->manipulateF('DELETE FROM xsa_abs_reminder WHERE entry_id = %s', ['integer'], [$entry->id]);
        (new StudentRepository($DIC->database()))->deleteClass($entry->id);
        (new ClassRepository($DIC->database()))->delete($entry->id);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        return false;
    }

    /**
     * A copy gets the class settings and the column mapping, never the
     * students or the access list; the copying user is its creator.
     */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        global $DIC;
        $classes = new ClassRepository($DIC->database());
        $source = $classes->get($from->id);
        $userId = $DIC->user()->getId();
        $copy = $classes->create($to->id, $userId);
        if ($source !== null) {
            $copy->formId = $source->formId;
            $copy->teacherName = $source->teacherName;
            $copy->teacherInitials = $source->teacherInitials;
            $classes->save($copy);
            $classes->saveColumnMap($to->id, $classes->columnMap($from->id));
        }
        $classes->setAccess($to->id, $userId);
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        // the students always follow Verwaltung › Klassenstammdaten (user decision 2026-12-16)
        (new Gui\DataGui($gui, $this->plugin))->sync();
        $page = match (true) {
            Gui\WriteGui::handles($command) => new Gui\WriteGui($gui, $this->plugin),
            in_array($command, Gui\CasesGui::COMMANDS, true) => new Gui\CasesGui($gui, $this->plugin),
            in_array($command, Gui\DataGui::COMMANDS, true) => new Gui\DataGui($gui, $this->plugin),
            in_array($command, Gui\AccessGui::COMMANDS, true) => new Gui\AccessGui($gui, $this->plugin),
            default => new Gui\ClassGui($gui, $this->plugin),
        };
        return $page->execute($command);
    }

    /** @return array<int, string> template id => "<school form> · <step> (minors/adults)" */
    private function templateUsage(): array
    {
        global $DIC;
        $forms = new Data\SchoolFormRepository($DIC->database());
        $stages = new Data\StageRepository($DIC->database());
        $usage = [];
        foreach ($forms->all() as $formId => $formTitle) {
            foreach (Data\Stage::GROUPS as $group) {
                foreach ($stages->forForm($formId, $group) as $stage) {
                    if ($stage->templateId > 0) {
                        $usage[$stage->templateId][] = sprintf($this->plugin->txt('abs_template_used_' . $group), $formTitle, $stage->position, $stage->title);
                    }
                }
            }
        }
        return array_map(static fn(array $lines): string => implode('; ', $lines), $usage);
    }
}
