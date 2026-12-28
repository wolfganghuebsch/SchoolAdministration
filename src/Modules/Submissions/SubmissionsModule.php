<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\CardProperties;
use SchoolAdministration\Module\CreationGate;
use SchoolAdministration\Module\EntryCommandGate;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\Submissions\Data\Submission;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\School\Staff;

/**
 * Module "Abgaben" (user decision 2026-12-17): what is collected in class
 * (Kopiergeld, a signed consent for a class trip …). One entry = one
 * submission: "Abgeben bis", optionally a sheet (from the administration or
 * uploaded) attached to the mails, reminders every … days until the
 * deadline and "Jetzt erinnern" to the students who have not handed in
 * (ILIAS mail, confirmed accounts only) and, if chosen, their parents.
 * The teacher ticks who has handed in. Every teacher of the Kollegium may
 * create one; the creator and the class teachers (and the school
 * management) tick, remind and delete. Never deleted automatically.
 */
final class SubmissionsModule implements ModuleInterface, ModuleConfigProvider, ProtectedEntries, CreationGate, EntryCommandGate, CardProperties, \SchoolAdministration\Module\DemoFilling
{
    public const ID = 'submissions';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_submissions';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_submissions_info';
    }

    public function hasDate(): bool
    {
        return false;
    }

    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\SheetsTab($gui, $plugin),
            new Config\TextsTab($gui, $plugin),
        ];
    }

    /** Every teacher of the Kollegium (while it is empty: everybody with "write"). */
    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return !Staff::isSetUp($objId)
            || (new \SchoolAdministration\Config\TeacherRepository($GLOBALS['DIC']->database(), $objId))->get($userId) !== null
            || Staff::isLead($objId, $refId, $userId);
    }

    public function mayRunCommand(Entry $entry, int $userId, string $command): bool
    {
        return $this->isOwner($entry, $userId);
    }

    /** The creator, the class teachers and the school management (while the Kollegium is empty: everybody with "write"). */
    private function isOwner(Entry $entry, int $userId): bool
    {
        global $DIC;
        $s = (new SubmissionRepository($DIC->database()))->get($entry->id);
        if ($s !== null && $s->createdBy === $userId) {
            return true;
        }
        foreach (\ilObject::_getAllReferences($entry->objId) as $refId) {
            if (Staff::isLead($entry->objId, (int) $refId, $userId) || !Staff::isSetUp($entry->objId)) {
                return true;
            }
        }
        return false;
    }

    public function getBackendTabs(): array
    {
        return [
            new ModuleTab('list', 'sbm_tab_list', 'sbmShow'),
            new ModuleTab('setup', 'sbm_tab_setup', 'sbmSetup'),
        ];
    }

    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new Gui\SubmissionGui($gui, $this->plugin))->execute('sbmShow');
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
        return in_array($command, Gui\SubmissionGui::SETUP_COMMANDS, true) ? 'setup' : 'list';
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return null;
    }

    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        return false;
    }

    public function mayAccess(Entry $entry, int $userId): bool
    {
        return $this->isOwner($entry, $userId);
    }

    public function mayDelete(Entry $entry, int $userId): bool
    {
        return $this->isOwner($entry, $userId);
    }

    public function entryCreated(Entry $entry, int $userId): void
    {
        global $DIC;
        $repo = new SubmissionRepository($DIC->database());
        $repo->save(new Submission($entry->id, $userId, null, 3));
        $repo->addColumn($entry->id, 0, $this->plugin->txt('sbm_col_done'), Data\Column::CHECK);
    }

    /** Demo: due in two weeks, three columns, about half of the class done; announced, no reminders. */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        $repo = new SubmissionRepository($db);
        $repo->save(new Submission($entry->id, $userId, date('Y-m-d', strtotime('+14 days')), 0, 0, false, '', time()));
        $repo->saveColumns($entry->id, [
            ['id' => null, 'title' => $this->plugin->txt('demo_sbm_col_consent'), 'kind' => Data\Column::CHECK],
            ['id' => null, 'title' => $this->plugin->txt('demo_sbm_col_money'), 'kind' => Data\Column::TEXT],
            ['id' => null, 'title' => $this->plugin->txt('demo_sbm_col_remark'), 'kind' => Data\Column::INFO],
        ]);
        $columns = $repo->columns($entry->id);
        $students = (new \SchoolAdministration\School\RecordEditor($db, $entry->objId, $userId))->students();
        foreach ($students as $i => $s) {
            if ($i % 3 !== 2) {
                $repo->tick($entry->id, $columns[0]->id, $s->id, $userId);
            }
            if ($i % 2 === 0) {
                $repo->setNote($entry->id, $columns[1]->id, $s->id, '15 €', $userId);
            }
            if ($i === 4) {
                $repo->setNote($entry->id, $columns[2]->id, $s->id, $this->plugin->txt('demo_sbm_remark'), $userId);
            }
        }
    }

    public function cardProperties(Entry $entry): array
    {
        global $DIC;
        $s = (new SubmissionRepository($DIC->database()))->get($entry->id);
        if ($s === null || $s->deadline === null) {
            return [];
        }
        return [$this->plugin->txt('sbm_deadline') => date('d.m.Y', (int) strtotime($s->deadline))];
    }

    public function getStatus(Entry $entry): string
    {
        global $DIC;
        $db = $DIC->database();
        $students = (new \SchoolAdministration\School\RecordEditor($db, $entry->objId, 0))->students();
        $repo = new SubmissionRepository($db);
        $columns = $repo->columns($entry->id);
        $ticks = $repo->ticks($entry->id);
        $texts = $repo->notes($entry->id);
        $done = count(array_filter($students, static fn($s): bool => Data\Column::missing($columns, $ticks, $texts, $s->id) === []));
        return sprintf($this->plugin->txt('sbm_status'), $done, count($students));
    }

    public function getDeletionSummary(Entry $entry): array
    {
        global $DIC;
        $count = (new SubmissionRepository($DIC->database()))->countTicks($entry->id);
        return $count > 0 ? [sprintf($this->plugin->txt('sbm_del_checks'), $count)] : [];
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        global $DIC;
        $repo = new SubmissionRepository($DIC->database());
        $s = $repo->get($entry->id);
        if ($s !== null && $s->fileRid !== '') {
            (new \SchoolAdministration\Config\ResourceFiles($DIC->resourceStorage()))->remove($s->fileRid);
        }
        $repo->delete($entry->id);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        return false;
    }

    /** A copy keeps the reminder settings and the sheet, never the ticks; not announced yet. */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        global $DIC;
        $repo = new SubmissionRepository($DIC->database());
        $source = $repo->get($from->id);
        $copy = new Submission($to->id, (int) $DIC->user()->getId(), null, $source?->remindDays ?? 3, 0, $source?->parents ?? false);
        if ($source !== null && $source->fileRid !== '') {
            $copy->fileRid = (new \SchoolAdministration\Config\ResourceFiles($DIC->resourceStorage()))->copy($source->fileRid);
        }
        $repo->save($copy);
        // the columns too (never ticks or notes)
        foreach ($repo->columns($from->id) as $pos => $column) {
            $repo->addColumn($to->id, $pos, $column->label($this->plugin->txt('sbm_col_done')), $column->kind);
        }
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        return (new Gui\SubmissionGui($gui, $this->plugin))->execute($command);
    }
}
