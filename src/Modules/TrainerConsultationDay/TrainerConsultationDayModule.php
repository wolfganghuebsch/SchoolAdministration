<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Hub\ClassGroups\ClassGroupRepository;
use SchoolAdministration\Hub\ClassGroups\ClassNames;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Import\StandardField;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleTab;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\Source;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\EntryMappingRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\CheckRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\ReviewGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingsGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\MappingGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SourcesGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SettingsGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\ViewGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Module: trainer consultation day ("Ausbildungssprechtag"). One entry is
 * one consultation day.
 *
 * View for everyone (ViewGui): header, my trainees, teams with booking via
 * the native booking pools, my bookings. Management (write): everyday use
 * first, Mail merge (upload data, Word template, preview and print) and
 * Consultation day (date, bookings); the finer settings under Presets
 * (field mapping, recipients, class groups, teams, booking setup, mail).
 */
final class TrainerConsultationDayModule implements ModuleInterface, \SchoolAdministration\Module\ModuleConfigProvider
{
    public const ID = 'trainerday';


    private \ilSchoolAdministrationEntryGUI $gui;
    private SourceRepository $repo;

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitleLangKey(): string
    {
        return 'mod_trainerday';
    }

    public function getDescriptionLangKey(): string
    {
        return 'mod_trainerday_info';
    }

    public function hasDate(): bool
    {
        return true;
    }

    /**
     * Module settings in the plugin administration: defaults, mails (cron)
     * and the field mapping patterns.
     */
    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\TrainerDefaultsTab($gui, $plugin),
            new Config\TrainerMailsTab($gui, $plugin),
            new \SchoolAdministration\Config\Gui\PatternsTab($gui, $plugin),
            new \SchoolAdministration\Config\Gui\LetterTemplatesTab($gui, $plugin, self::ID),
        ];
    }

    /**
     * One workflow in five numbered steps (main tabs), then "Advanced"
     * with the rarely needed pages: 1. Date (date, times, teams), 2. Data
     * (upload, check), 3. Access (group, booking list, accounts/codes),
     * 4. Letter (template, preview & print), 5. Bookings (overview, list
     * & export). Each step shows its status on top (StepStatus). The
     * entry settings (title, description) are "Advanced › Settings".
     */
    public function getBackendTabs(): array
    {
        return [
            ModuleTab::withSubTabs('step1', 'step_1', new ModuleTab('date', 'step_1', 'settings')),
            ModuleTab::withSubTabs('step2', 'step_2', new ModuleTab('sources', 'step_2', 'sources')),
            ModuleTab::withSubTabs('step3', 'step_3', new ModuleTab('setup', 'step_3', 'bookingSetup')),
            ModuleTab::withSubTabs(
                'step4',
                'step_4',
                new ModuleTab('template', 'tcd_sub_template', 'template'),
                new ModuleTab('preview', 'tcd_sub_preview', 'letters'),
            ),
            ModuleTab::withSubTabs(
                'step5',
                'step_5',
                new ModuleTab('overview', 'tcd_sub_overview', 'bookingOverview'),
                new ModuleTab('bookings', 'tcd_sub_bookings', 'bookings'),
            ),
            ModuleTab::withSubTabs(
                'advanced',
                'tcd_tab_advanced',
                new ModuleTab('mapping', 'tcd_tab_mapping', 'mapping'),
                new ModuleTab('recipients', 'tcd_tab_recipients', 'recipients'),
                new ModuleTab('classes', 'tcd_set_classes', 'classes'),
                new ModuleTab('mail', 'tcd_set_mail', 'mail'),
                new ModuleTab('setupAdvanced', 'bks_advanced', 'bookingAdvanced'),
                new ModuleTab('entry', 'tcd_sub_entry', 'editEntry'),
            ),
        ];
    }

    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new ViewGui($gui, $this->plugin))->render();
    }

    public function getViewCommands(): array
    {
        return ViewGui::COMMANDS;
    }

    public function executeViewCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        return (new ViewGui($gui, $this->plugin))->execute($command);
    }

    public function getActiveSubTabId(string $command): ?string
    {
        return match (true) {
            in_array($command, MappingGui::COMMANDS, true) => 'mapping',
            $command === 'recipients' => 'recipients',
            $command === 'bookingOverview' => 'overview',
            in_array($command, BookingsGui::COMMANDS, true) => 'bookings',
            in_array($command, BookingSetupGui::ADVANCED_COMMANDS, true) => 'setupAdvanced',
            in_array($command, BookingSetupGui::COMMANDS, true) => 'setup',
            in_array($command, ['editEntry', 'saveEntry'], true) => 'entry',
            default => SettingsGui::getSubTabId($command) ?? 'sources',
        };
    }

    public function getActiveTabId(string $command): string
    {
        $sub = $this->getActiveSubTabId($command);
        foreach ($this->getBackendTabs() as $tab) {
            foreach ($tab->subTabs as $subTab) {
                if ($subTab->id === $sub) {
                    return $tab->id;
                }
            }
        }
        return 'step1';
    }

    /**
     * Companies (one account per company, used by its trainers) see
     * consultation days in the hub: users with a global role mapped to
     * them in Administration > Roles.
     */
    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        global $DIC;
        $db = $DIC->database();
        $roleIds = (new EntityRoleRepository($db))->getRoles(Entity::COMPANIES);
        if ($roleIds !== [] && $DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($userId, $roleIds)) {
            return true;
        }
        // teachers of a team and administrators/tutors of the group (tab "Overview")
        foreach ((new TeamRepository($db))->getByEntry($entry->id) as $team) {
            if (in_array($userId, $team->userIds, true)) {
                return true;
            }
        }
        $grp = (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository($db))->get($entry->id)->grpRefId;
        if ($grp > 0 && \ilObject::_exists($grp, true) && !\ilObject::_isInTrash($grp)) {
            $members = \ilGroupParticipants::_getInstanceByObjId((int) \ilObject::_lookupObjId($grp));
            return $members->isAdmin($userId) || $members->isTutor($userId);
        }
        return false;
    }

    public function getStatus(Entry $entry): string
    {
        global $DIC;
        $sources = (new SourceRepository($DIC->database()))->getByEntry($entry->id);
        $rows = array_sum(array_map(static fn(Source $s) => $s->rowCount, $sources));
        return sprintf($this->txt('tcd_status'), count($sources), $rows);
    }

    public function notifiesOnDelete(Entry $entry): bool
    {
        global $DIC;
        return (new \SchoolAdministration\Accounts\AccountRepository($DIC->database()))->byEntry($entry->id) !== [];
    }

    public function deleteEntryData(Entry $entry, bool $notify = true): void
    {
        global $DIC;
        $db = $DIC->database();
        $days = new DaySettingsRepository($db);
        (new EntryTemplates($entry->id, $db, $DIC->resourceStorage()))->deleteAll();
        (new SourceRepository($db))->deleteByEntry($entry->id);
        (new EntryMappingRepository($db))->delete($entry->id);
        (new PlaceholderMapRepository($db))->delete($entry->id);
        (new CheckRepository($db))->deleteEntry($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Data\MissingRepository($db))->deleteEntry($entry->id);
        $days->delete($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock($db))->delete($entry->id);
        (new TeamRepository($db))->deleteByEntry($entry->id);
        (new ClassGroupRepository($db))->deleteByEntry($entry->id);
        // group and booking pool are deleted for good (with the bookings), the
        // accounts the plugin created or took over for this day are deleted
        $setup = (new BookingSetupRepository($db))->get($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess($db, $this->plugin))->takeOver($entry);
        (new \SchoolAdministration\Accounts\AccountService($db))->deleteEntry($entry->id, $notify);
        $this->deleteForGood($setup);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository($db))->deleteEntry($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Notify\NoticeRepository($db))->deleteEntry($entry->id);
        (new BookingSetupRepository($db))->delete($entry->id);
        (new RegistrationCodes($db))->deleteEntry($entry->id);
    }

    public function getDeletionSummary(Entry $entry): array
    {
        global $DIC;
        $db = $DIC->database();
        $setup = (new BookingSetupRepository($db))->get($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess($db, $this->plugin))->takeOver($entry);
        $lines = [];
        foreach ([[$setup->grpRefId, 'grp', 'del_group'], [$setup->poolRefId, 'book', 'del_pool']] as [$refId, $type, $key]) {
            if ($refId > 0 && \ilObject::_exists($refId, true, $type) && !\ilObject::_isInTrash($refId)) {
                $lines[] = sprintf($this->plugin->txt($key), \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)));
            }
        }
        $accounts = (new \SchoolAdministration\Accounts\AccountRepository($db))->byEntry($entry->id);
        $byOrigin = array_count_values(array_column($accounts, 'origin'));
        $lines[] = sprintf(
            $this->plugin->txt('del_accounts'),
            $byOrigin[\SchoolAdministration\Accounts\AccountRepository::ORIGIN_ACCOUNT] ?? 0,
            $byOrigin[\SchoolAdministration\Accounts\AccountRepository::ORIGIN_CODE] ?? 0
        );
        $lines[] = sprintf($this->plugin->txt('del_bookings'), array_sum(\SchoolAdministration\Accounts\AccountService::bookingCounts($setup->poolRefId)));
        return $lines;
    }

    /**
     * Group (with the pool and the web link inside) and a pool outside of it
     * are deleted for good, with their reservations, not moved to the trash
     * (it is never emptied). In the tree: core deletion directly from the
     * tree; on top of the trash: core removal from the trash; inside another
     * trashed subtree: left for that one.
     */
    private function deleteForGood(\SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup $setup): void
    {
        global $DIC;
        foreach ([[$setup->grpRefId, 'grp'], [$setup->poolRefId, 'book']] as [$refId, $type]) {
            if ($refId <= 0 || !\ilObject::_exists($refId, true, $type)) {
                continue;
            }
            try {
                if (!\ilObject::_isInTrash($refId)) {
                    $DIC->repository()->internal()->domain()->deletion()->removeObjectsFromSystemByRefIds([$refId], true);
                } elseif (in_array(-$refId, \ilTree::lookupTreesForNode($refId), true)) {
                    \ilRepUtil::removeObjectsFromSystem([$refId]);
                }
            } catch (\Throwable $e) {
                $DIC->logger()->root()->warning('xsa: could not delete ' . $refId . ': ' . $e->getMessage());
            }
        }
    }

    /** Copies settings, own letter templates, field mapping, teams and class groups; data sources (personal data) are not copied. */
    public function copyEntryData(Entry $from, Entry $to): void
    {
        global $DIC;
        $db = $DIC->database();
        $days = new DaySettingsRepository($db);
        $days->copy($from->id, $to->id, (new EntryTemplates($from->id, $db, $DIC->resourceStorage()))->copyTo($to->id));
        (new EntryMappingRepository($db))->copy($from->id, $to->id);
        (new PlaceholderMapRepository($db))->copy($from->id, $to->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Data\MissingRepository($db))->copyExtraColumns($from->id, $to->id);
        (new TeamRepository($db))->copy($from->id, $to->id);
        (new ClassGroupRepository($db))->copy($from->id, $to->id);
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        global $DIC;
        $this->gui = $gui;
        $this->repo = new SourceRepository($DIC->database());

        // "Briefe sind versendet": nothing of data, access and letters changes any more
        $page = \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::blockedPage($command);
        if ($page !== null && \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($gui->getEntry()->id)) {
            $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $this->plugin->txt('lock_blocked'), true);
            $DIC->ctrl()->redirect($gui, $page);
        }

        if (in_array($command, SourcesGui::COMMANDS, true)) {
            return (new SourcesGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, MappingGui::COMMANDS, true)) {
            return (new MappingGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, ReviewGui::COMMANDS, true)) {
            return (new ReviewGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, BookingSetupGui::COMMANDS, true)) {
            return (new BookingSetupGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, BookingsGui::COMMANDS, true)) {
            return (new BookingsGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, SettingsGui::COMMANDS, true)) {
            return (new SettingsGui($gui, $this->plugin))->execute($command);
        }

        return $command === 'recipients'
            ? $this->showRecipients()
            : (new SourcesGui($gui, $this->plugin))->execute('sources');
    }

    // ---------------------------------------------------------------------
    // Recipients
    // ---------------------------------------------------------------------

    private function showRecipients(): string
    {
        global $DIC;
        $f = $DIC->ui()->factory();
        $r = $DIC->ui()->renderer();

        $trainees = $this->repo->getTrainees($this->gui->getEntry()->id);
        if ($trainees === []) {
            return $r->render($f->messageBox()->info($this->txt('tcd_no_sources'))->withButtons([
                $f->button()->primary($this->txt('step_to_upload'), $DIC->ctrl()->getLinkTarget($this->gui, 'sources')),
            ]));
        }

        $grouper = new RecipientGrouper();
        $groupColumn = $this->repo->getGroupColumn($this->gui->getEntry()->id);
        $recipients = $grouper->group($trainees, $groupColumn);
        $html = Intro::html($this->plugin, 'tcd_recipients_info');

        $duplicates = $grouper->findPossibleDuplicates($recipients);
        if ($duplicates !== []) {
            $items = array_map(
                fn(array $pair) => '<li>' . $this->e($pair[0]->getDisplayName()) . ' &harr; '
                    . $this->e($pair[1]->getDisplayName()) . '</li>',
                $duplicates
            );
            $html .= $r->render($f->messageBox()->confirmation($this->txt('tcd_possible_duplicates')))
                . '<ul>' . implode('', $items) . '</ul>';
        }

        $html .= $this->renderGroupHint($groupColumn);
        $html .= $this->renderUnmatchedClasses($trainees);

        $withoutEmail = count(array_filter($recipients, static fn(Recipient $rec) => $rec->getEmail() === ''));
        $html .= '<p>' . sprintf(
            $this->txt('tcd_recipients_summary'),
            count($recipients),
            count($trainees),
            $withoutEmail
        ) . '</p>';

        $records = [];
        foreach (array_values($recipients) as $no => $recipient) {
            $names = array_map(
                static fn($t) => trim(
                    $t->get(StandardField::TRAINEE_FIRST_NAME->value) . ' '
                    . $t->get(StandardField::TRAINEE_LAST_NAME->value)
                ) . ' (' . ($t->get(StandardField::TRAINEE_CLASS->value) ?: $t->sourceLabel) . ')',
                $recipient->getTrainees()
            );
            $trainer = trim($recipient->get(StandardField::TRAINER_FIRST_NAME->value) . ' '
                . $recipient->get(StandardField::TRAINER_LAST_NAME->value));
            $company = $recipient->get(StandardField::COMPANY->value);
            if ($trainer === '' && $company === '') {
                $trainer = $recipient->groupValue;
            }
            $records[] = [
                'id' => (string) $no,
                'data' => [
                    'trainer' => ListTable::text($trainer),
                    'company' => ListTable::text($company),
                    'email' => ListTable::text($recipient->getEmail()),
                    'count' => count($recipient->getTrainees()),
                    'trainees' => ListTable::multiline(implode("\n", $names)),
                ],
                'sort' => ['trainer' => $trainer, 'company' => $company, 'email' => $recipient->getEmail()],
            ];
        }
        $column = $f->table()->column();
        $table = new ListTable('xsa_tcd_recipients', $this->txt('tcd_tab_recipients'), [
            'trainer' => $column->text($this->txt('tcd_trainer')),
            'company' => $column->text($this->txt('tcd_field_company')),
            'email' => $column->text($this->txt('tcd_field_trainer_email')),
            'count' => $column->number($this->txt('tcd_trainee_count')),
            'trainees' => $column->text($this->txt('tcd_trainees'))->withIsSortable(false),
        ], $records);

        return $html . $table->render();
    }

    /**
     * Which column decides who gets one letter ("one letter per", field
     * mapping), with a link to the field mapping; a clear hint if none.
     */
    private function renderGroupHint(?string $groupColumn): string
    {
        global $DIC;
        $f = $DIC->ui()->factory();
        $r = $DIC->ui()->renderer();
        $button = $f->button()->standard($this->txt('tcd_map_open'), $DIC->ctrl()->getLinkTarget($this->gui, 'mapping'));
        if ($groupColumn === null) {
            return $r->render($f->messageBox()->failure($this->e($this->txt('tcd_group_missing')))->withButtons([$button]));
        }
        return '<p>' . $this->e(sprintf($this->txt('tcd_group_info'), $groupColumn)) . ' '
            . $r->render($f->link()->standard($this->txt('tcd_map_open'), $DIC->ctrl()->getLinkTarget($this->gui, 'mapping'))) . '</p>';
    }

    /**
     * Hint: classes of the data sources that no class group of the entry
     * matches (Settings > Class groups).
     *
     * @param list<\SchoolAdministration\Recipients\Trainee> $trainees
     */
    private function renderUnmatchedClasses(array $trainees): string
    {
        global $DIC;
        $classes = array_map(static fn($t) => (string) $t->get(StandardField::TRAINEE_CLASS->value), $trainees);
        $groups = (new ClassGroupRepository($DIC->database()))->getByEntry($this->gui->getEntry()->id);
        $unmatched = ClassNames::unmatched($classes, array_values($groups));
        if ($unmatched === []) {
            return '';
        }
        $text = sprintf(
            $this->txt($groups === [] ? 'tcd_classes_none_hint' : 'tcd_classes_unmatched_hint'),
            implode(', ', $unmatched)
        );
        return $DIC->ui()->renderer()->render($DIC->ui()->factory()->messageBox()->info($text));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function tpl(): \ilGlobalTemplateInterface
    {
        global $DIC;
        return $DIC->ui()->mainTemplate();
    }

    private function info(string $langKey): string
    {
        global $DIC;
        $f = $DIC->ui()->factory();
        return $DIC->ui()->renderer()->render($f->messageBox()->info($this->txt($langKey)));
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function lng(string $key): string
    {
        global $DIC;
        return $DIC->language()->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
