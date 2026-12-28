<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\CardProperties;
use SchoolAdministration\Module\CreationGate;
use SchoolAdministration\Module\DemoFilling;
use SchoolAdministration\Module\EntryCommandGate;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Module\OverviewSource;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Plan;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;

/**
 * Module "Klassenbuch" (user messages 2026-12-27): attendance, remarks,
 * subject and content per block of hours, as in a classic class book. Every
 * teacher of the Kollegium enters and reads; statistics and setup only for
 * the class teachers and the school management. No reader view, nobody
 * outside the Kollegium (also not other teachers who may visit the group).
 */
final class ClassBookModule implements ModuleInterface, ModuleConfigProvider, ProtectedEntries, CreationGate, EntryCommandGate, OverviewSource, DemoFilling, CardProperties
{
    public const ID = 'classbook';
    /** Everybody else of the Kollegium has the rest. */
    private const LEAD_COMMANDS = ['cbExcuse', 'cbExcuseAll', 'cbExcuseLate', 'cbExcuseAuto', 'cbStats', 'cbSetup', 'cbSetupSave', ...Gui\BackupGui::COMMANDS, ...Gui\TimetableGui::COMMANDS, 'editEntry', 'saveEntry'];

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_classbook';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_classbook_info';
    }

    public function hasDate(): bool
    {
        return false;
    }

    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\HoursTab($gui, $plugin),
            new Config\SymbolsTab($gui, $plugin),
            new Config\FormatTab($gui, $plugin),
            new Config\ShareTab($gui, $plugin),
            new Config\DeadlineTab($gui, $plugin),
            new Config\BackupTab($gui, $plugin),
            new Config\KeepTab($gui, $plugin),
        ];
    }

    private static function repo(): BookRepository
    {
        global $DIC;
        return new BookRepository($DIC->database());
    }

    /** Class teachers and the school management (while the Kollegium is empty: everybody with "write"). */
    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return Staff::mayDoAll($objId, $refId, $userId);
    }

    /** Statistics, setup and deleting: class teachers and the school management. */
    public function isLead(Entry $entry, int $userId): bool
    {
        foreach (\ilObject::_getAllReferences($entry->objId) as $refId) {
            if (Staff::mayDoAll($entry->objId, (int) $refId, $userId)) {
                return true;
            }
        }
        return false;
    }

    public function mayAccess(Entry $entry, int $userId): bool
    {
        global $DIC;
        return $this->isLead($entry, $userId)
            || (new TeacherRepository($DIC->database(), $entry->objId))->get($userId) !== null;
    }

    public function mayDelete(Entry $entry, int $userId): bool
    {
        return $this->isLead($entry, $userId);
    }

    public function mayRunCommand(Entry $entry, int $userId, string $command): bool
    {
        return in_array($command, self::LEAD_COMMANDS, true) ? $this->isLead($entry, $userId) : $this->mayAccess($entry, $userId);
    }

    public function getBackendTabs(): array
    {
        return [
            new ModuleTab('enter', 'cb_tab_enter', 'cbShow'),
            new ModuleTab('week', 'cb_tab_week', 'cbWeek'),
            new ModuleTab('excuse', 'cb_tab_excuse', 'cbExcuse'),
            new ModuleTab('stats', 'cb_tab_stats', 'cbStats'),
            new ModuleTab('backup', 'cb_tab_backup', Gui\BackupGui::COMMAND),
            new ModuleTab('setup', 'sbm_tab_setup', 'cbSetup'),
        ];
    }

    public function getActiveTabId(string $command): string
    {
        if (in_array($command, Gui\BackupGui::COMMANDS, true)) {
            return 'backup';
        }
        if (in_array($command, Gui\TimetableGui::COMMANDS, true)) {
            return 'setup';
        }
        return match ($command) {
            'cbWeek', 'cbWeekMarks', 'cbHistory' => 'week',
            'cbExcuse', 'cbExcuseAll', 'cbExcuseLate', 'cbExcuseAuto' => 'excuse',
            'cbStats' => 'stats',
            'cbSetup', 'cbSetupSave' => 'setup',
            default => 'enter',
        };
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return null;
    }

    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return $this->executeCommand($gui, 'cbShow');
    }

    public function getViewCommands(): array
    {
        return [];
    }

    public function executeViewCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        return $this->renderView($gui);
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        return (new Gui\BookGui($gui, $this->plugin, $this))->execute($command);
    }

    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        return false;
    }

    public function entryCreated(Entry $entry, int $userId): void
    {
        self::repo()->saveSettings($entry->id, BookRepository::MODE_SELECT, BookRepository::DEFAULT_WEEKDAYS);
    }

    public function cardProperties(Entry $entry): array
    {
        $periods = self::repo()->periods($entry->id);
        if ($periods === []) {
            return [];
        }
        $day = static fn (string $date): string => date('d.m.Y', (int) strtotime($date));
        return [$this->plugin->txt('cb_periods_label') => $day(min(array_column($periods, 'from'))) . ' – ' . $day(max(array_column($periods, 'to')))];
    }

    public function getStatus(Entry $entry): string
    {
        $days = self::repo()->usedDays($entry->id);
        return $days === []
            ? $this->plugin->txt('cb_status_none')
            : sprintf($this->plugin->txt('cb_status'), date('d.m.Y', (int) strtotime(max($days))));
    }

    public function openSteps(Entry $entry, int $userId): array
    {
        global $DIC;
        if (!$this->isLead($entry, $userId)) {
            return [];
        }
        $steps = [];
        foreach (['cb_open' => self::repo()->countOpen($entry->id), 'cb_open_hours' => count(self::repo()->openHours($entry->id, date('Y-m-d')))] as $key => $n) {
            if ($n > 0) {
                $steps[] = ['date' => '', 'text' => sprintf($this->plugin->txt($key), $n)];
            }
        }
        $changed = self::repo()->lastChange($entry->id);
        $end = max(['', ...array_column(self::repo()->periods($entry->id), 'to')]);
        if ($changed > 0 && $end !== '' && $end < date('Y-m-d') && (new Backup\BackupLog($DIC->database()))->newest($entry->id) < $changed) {
            $steps[] = ['date' => '', 'text' => $this->plugin->txt('cb_backup_end')];
        } elseif ($changed > 0 && !Demo::isDemo($entry->objId) && (new ClassBookSettings())->backupOn() && in_array($userId, Staff::classTeachers($entry->objId), true)) {
            $passwords = Backup\BackupPassword::create();
            if (!$passwords->isSet($userId) && !$passwords->hasDeclined($userId)) {
                $steps[] = ['date' => '', 'text' => $this->plugin->txt('cb_backup_todo')];
            }
        }
        return $steps;
    }

    public function overviewDates(Entry $entry): array
    {
        return [];
    }

    public function getDeletionSummary(Entry $entry): array
    {
        $days = count(self::repo()->usedDays($entry->id));
        return $days > 0 ? [sprintf($this->plugin->txt('cb_del_days'), $days)] : [];
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        self::repo()->delete($entry->id);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        return false;
    }

    /** A copy keeps the weekdays and the way of entering, never periods or entries. */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        $settings = self::repo()->settings($from->id);
        self::repo()->saveSettings($to->id, $settings['mode'], $settings['weekdays']);
        global $DIC;
        $shared = new Share\ShareRepository($DIC->database());
        $shared->saveOn($to->id, $shared->isOn($from->id));
    }

    /** Demo: the last two weeks and the next two, four blocks entered on each of the last days. */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $repo = self::repo();
        $today = date('Y-m-d');
        $repo->savePeriods($entry->id, [['from' => Plan::add(Plan::monday($today), -14), 'to' => Plan::add(Plan::monday($today), 18)]]);
        $students = (new RecordEditor($DIC->database(), $entry->objId, $userId))->students();
        $subjects = explode('|', $this->plugin->txt('demo_cb_subjects'));
        $contents = explode('|', $this->plugin->txt('demo_cb_contents'));
        $tasks = explode('|', $this->plugin->txt('demo_cb_tasks'));
        $blocks = array_map('strval', array_keys((new ClassBookSettings())->blocks()->all()));
        $plan = $repo->plan($entry->id);
        $day = $today;
        for ($n = 0; $n < 5 && ($day = $plan->previous($day)) !== null; $n++) {
            foreach (array_slice($blocks, 0, 3) as $b => $block) {
                $i = ($n + $b) % count($subjects);
                $repo->saveLesson($entry->id, $day, $block, ['subject' => $subjects[$i], 'content' => $contents[$i] ?? '']
                    + (($tasks[$i] ?? '') !== '' ? ['task' => $tasks[$i], 'due' => $plan->next($day) ?? ''] : []), $userId);
                foreach ($students as $s => $student) {
                    [$mark, $minutes, $note] = match (true) {
                        $s === 1 && $n === 2 => [Marks::UNEXCUSED, 0, ''],
                        $s === 3 && $n < 2 => [Marks::CERTIFICATE, 0, ''],
                        $s === 4 && $b === 0 && $n % 2 === 0 => [Marks::LATE, 10, $n === 0 ? $this->plugin->txt('demo_cb_note_late') : ''],
                        $s === 6 && $n === 1 && $b === 2 => [Marks::EXCUSED, 0, $this->plugin->txt('demo_cb_note_left')],
                        $s === 7 && $n === 0 => [Marks::OPEN, 0, ''],
                        default => [Marks::PRESENT, 0, ''],
                    };
                    $repo->saveMark($entry->id, $day, $block, $student->id, $mark, $minutes, $note, $userId);
                }
                $repo->close($entry->id, $day, $block, $userId);
            }
        }
    }
}
