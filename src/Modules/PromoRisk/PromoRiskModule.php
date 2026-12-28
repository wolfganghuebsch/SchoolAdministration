<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\CreationGate;
use SchoolAdministration\Module\EntryCommandGate;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\School\Staff;

/**
 * Module "Gefährdung der Versetzung": twice a year the grade conference
 * fixes a risk level per subject for some students; the class teacher
 * enters them in a matrix and prints the letters as a mail merge. One
 * entry = one conference. Only class teachers and the school management
 * (while the Kollegium is empty: everybody with "write", as before); the
 * other teachers of the Kollegium nothing (user decision 2026-12-16).
 */
final class PromoRiskModule implements ModuleInterface, ModuleConfigProvider, ProtectedEntries, CreationGate, EntryCommandGate, \SchoolAdministration\Module\DemoFilling, \SchoolAdministration\Module\OverviewSource, \SchoolAdministration\Module\CreationHint
{
    public const ID = 'promorisk';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    /** A new conference: nothing copied (user decision 2026-12-16); dates and subjects come in "Einrichten". */
    public static function newEntry(\ilDBInterface $db, int $entryId, int $userId): Data\PrEntry
    {
        $entry = new Data\PrEntry($entryId, null, date('Y-m-d'), [], $userId);
        (new Data\PrRepository($db))->save($entry);
        return $entry;
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_promorisk';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_promorisk_info';
    }

    public function hasDate(): bool
    {
        return false;
    }

    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\TracksTab($gui, $plugin),
            new Config\TextsTab($gui, $plugin),
            new Config\GeneralTab($gui, $plugin),
        ];
    }

    /** Class teachers and the school management (everybody with "write" while the Kollegium is empty). */
    private function mayAll(int $objId, int $userId): bool
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (Staff::mayDoAll($objId, (int) $refId, $userId)) {
                return true;
            }
        }
        return false;
    }

    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return Staff::mayDoAll($objId, $refId, $userId) && $this->isFullTime($objId);
    }

    /** Blue letters exist only for full-time classes (user decision 2026-12-27). */
    private function isFullTime(int $objId): bool
    {
        global $DIC;
        return FullTime::isFullTime($DIC->database(), $objId);
    }

    public function creationHint(int $objId, int $refId, int $userId): string
    {
        return Staff::mayDoAll($objId, $refId, $userId) && !$this->isFullTime($objId) ? $this->plugin->txt('pr_only_full_time') : '';
    }

    public function mayAccess(Entry $entry, int $userId): bool
    {
        return $this->mayAll($entry->objId, $userId);
    }

    public function mayDelete(Entry $entry, int $userId): bool
    {
        return $this->mayAll($entry->objId, $userId);
    }

    public function mayRunCommand(Entry $entry, int $userId, string $command): bool
    {
        return $this->mayAll($entry->objId, $userId);
    }

    public function entryCreated(Entry $entry, int $userId): void
    {
        global $DIC;
        self::newEntry($DIC->database(), $entry->id, $userId);
    }

    /** Demo: conference in a week, four subjects, three students with a level and their subjects. */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        $repo = new Data\PrRepository($db);
        $pr = $repo->get($entry->id) ?? self::newEntry($db, $entry->id, $userId);
        $pr->conferenceDate = date('Y-m-d', strtotime('+7 days'));
        $pr->letterDate = date('Y-m-d', strtotime('+8 days'));
        $pr->subjects = array_map(
            fn(string $key): string => $this->plugin->txt($key),
            ['demo_subject_german', 'demo_subject_math', 'demo_subject_english', 'demo_subject_politics']
        );
        $repo->save($pr);
        StudentSync::run($db, $entry->objId, $entry->id);
        $levels = (new Data\LevelRepository($db, $this->plugin))->forTrack(\ilObjSchoolAdministration::lookupSchoolFormId($entry->objId));
        if ($levels === []) {
            return;
        }
        $students = $repo->students($entry->id);
        $picks = [[1, 0, [1]], [5, count($levels) - 1, [0, 1, 2]], [9, 0, [2]]];
        foreach ($picks as [$index, $level, $subjects]) {
            $s = $students[$index] ?? null;
            if ($s === null) {
                continue;
            }
            $repo->setValue($entry->id, (int) $s['id'], Data\RiskCalc::LEVEL, $levels[$level]->code);
            foreach ($subjects as $n) {
                $repo->setValue($entry->id, (int) $s['id'], $pr->subjects[$n], 'x');
            }
        }
    }

    public function getBackendTabs(): array
    {
        return [
            new ModuleTab('matrix', 'pr_tab_matrix', 'prShow'),
            new ModuleTab('subjects', 'pr_tab_subjects', 'prSubjects'),
            new ModuleTab('letters', 'pr_tab_letters', 'prLetters'),
            new ModuleTab('setup', 'pr_tab_setup', 'prSetup'),
        ];
    }

    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new Gui\MatrixGui($gui, $this->plugin))->execute('prShow');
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
            in_array($command, Gui\SetupGui::COMMANDS, true) => 'setup',
            in_array($command, Gui\SetupGui::SUBJECT_COMMANDS, true) => 'subjects',
            in_array($command, Gui\LettersGui::COMMANDS, true) => 'letters',
            default => 'matrix',
        };
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return null;
    }

    /** Letters not marked as sent (everybody who sees the entry may send them). */
    public function openSteps(Entry $entry, int $userId): array
    {
        global $DIC;
        $db = $DIC->database();
        $repo = new Data\PrRepository($db);
        $pr = $repo->get($entry->id);
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($entry->objId);
        if ($pr === null || !$pr->isSetUp() || $track <= 0 || !$this->isFullTime($entry->objId)) {
            return [];
        }
        $levels = (new Data\LevelRepository($db, $this->plugin))->forTrack($track);
        $values = $repo->values($entry->id);
        $day = new \DateTimeImmutable($pr->letterDate !== '' ? $pr->letterDate : 'today');
        $groups = [];
        foreach (Data\ConferenceStudents::load($db, $entry->objId, $entry->id) as $id => $item) {
            if (Data\RiskCalc::studentLevel($values[$id] ?? [], $pr->subjects, $levels) !== null) {
                $groups[] = Data\PrLetterValues::group($item['student'], $day);
            }
        }
        $open = $groups === [] ? 0 : Data\ConferenceStudents::unsent($groups, (new Data\SentRepository($db, $DIC->resourceStorage()))->forEntry($entry->id));
        return $open > 0 ? [['date' => substr((string) $pr->conferenceDate, 0, 10), 'text' => sprintf($this->plugin->txt('ov_letters_open'), $open)]] : [];
    }

    public function overviewDates(Entry $entry): array
    {
        global $DIC;
        $date = (string) (new Data\PrRepository($DIC->database()))->get($entry->id)?->conferenceDate;
        return $date === '' ? [] : [[
            'date' => substr($date, 0, 10),
            'time' => '',
            'title' => sprintf($this->plugin->txt('ov_conference'), \ilObjSchoolAdministration::lookupClassTitle($entry->objId)),
        ]];
    }

    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        return false;
    }

    /** Number of students with a risk level (no names). */
    public function getStatus(Entry $entry): string
    {
        global $DIC;
        return sprintf($this->plugin->txt('pr_status'), count((new Data\PrRepository($DIC->database()))->values($entry->id)));
    }

    public function getDeletionSummary(Entry $entry): array
    {
        global $DIC;
        $count = count((new Data\PrRepository($DIC->database()))->values($entry->id));
        $sent = count((new Data\SentRepository($DIC->database(), $DIC->resourceStorage()))->forEntry($entry->id));
        return array_merge(
            $count > 0 ? [sprintf($this->plugin->txt('pr_del_students'), $count)] : [],
            $sent > 0 ? [sprintf($this->plugin->txt('pr_del_sent'), $sent)] : []
        );
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        global $DIC;
        (new Data\SentRepository($DIC->database(), $DIC->resourceStorage()))->deleteForEntry($entry->id);
        (new Data\PrRepository($DIC->database()))->delete($entry->id);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        return false;
    }

    /** A copy keeps only the subjects (like an own template), never students, levels or dates. */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        global $DIC;
        $repo = new Data\PrRepository($DIC->database());
        $old = $repo->get($from->id);
        $new = self::newEntry($DIC->database(), $to->id, (int) $DIC->user()->getId());
        $new->subjects = $old?->subjects ?? [];
        $repo->save($new);
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        $page = match (true) {
            in_array($command, Gui\SetupGui::COMMANDS, true), in_array($command, Gui\SetupGui::SUBJECT_COMMANDS, true) => new Gui\SetupGui($gui, $this->plugin),
            in_array($command, Gui\LettersGui::COMMANDS, true) => new Gui\LettersGui($gui, $this->plugin),
            default => new Gui\MatrixGui($gui, $this->plugin),
        };
        $html = $page->execute($command);
        if ($this->isFullTime($gui->getEntry()->objId)) {
            return $html;
        }
        // an entry made before stays, only with this hint
        global $DIC;
        return $DIC->ui()->renderer()->render($DIC->ui()->factory()->messageBox()->info(
            $this->plugin->txt('pr_only_full_time')
        )) . $html;
    }

    /** Everything of an education programme when it is deleted (General › Bildungsgänge). */
    public static function deleteTrack(\ilDBInterface $db, int $trackId): void
    {
        $templates = new Data\PrTemplateRepository($db);
        $letters = new \SchoolAdministration\Config\LetterTemplateRepository($db, self::ID);
        global $DIC;
        $files = new \SchoolAdministration\Config\ResourceFiles($DIC->resourceStorage());
        foreach ($templates->templateIds($trackId) as $templateId) {
            $files->remove((string) ($letters->get($templateId)['rid'] ?? ''));
            $letters->delete($templateId);
        }
        $templates->delete($trackId);
        (new Data\LevelRepository($db))->delete($trackId);
        (new Data\TrackTexts($db))->delete($trackId);
    }
}
