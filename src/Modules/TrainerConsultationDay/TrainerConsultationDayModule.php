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
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingsGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\DayGapsGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\InvitationGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\MappingGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\StepStatus;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SchoolDataGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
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
final class TrainerConsultationDayModule implements ModuleInterface, \SchoolAdministration\Module\ModuleConfigProvider, \SchoolAdministration\Module\EntryCommandGate, \SchoolAdministration\Module\CreationGate, \SchoolAdministration\Module\EntryWorkflow, \SchoolAdministration\Module\EntryPreparation, \SchoolAdministration\Module\FolderEntry, \SchoolAdministration\Module\OverviewSource, \SchoolAdministration\Module\LockableEntry, \SchoolAdministration\Module\EntryAudience, \SchoolAdministration\Module\DemoFilling
{
    /**
     * Teachers of the Kollegium who are no class teacher may only look at
     * the bookings (step 5); class teachers and the school management may
     * do everything (School\Staff, user decision 2026-12-16).
     */
    public function mayRunCommand(Entry $entry, int $userId, string $command): bool
    {
        if (in_array($command, ['bookingOverview', ...BookingsGui::COMMANDS], true)) {
            return true;
        }
        foreach (\ilObject::_getAllReferences($entry->objId) as $refId) {
            if (\SchoolAdministration\School\Staff::mayDoAll($entry->objId, (int) $refId, $userId)) {
                return true;
            }
        }
        return false;
    }

    public function mayCreate(int $objId, int $refId, int $userId): bool
    {
        return \SchoolAdministration\School\Staff::mayDoAll($objId, $refId, $userId);
    }

    /** Date, times and two teams: step 1 is done, the invitations can be looked at at once. Access stays open (no accounts for demo data). */
    public function fillDemo(Entry $entry, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        $days = new DaySettingsRepository($db);
        $days->save($days->get($entry->id));
        $teams = new TeamRepository($db);
        $teams->save(new Settings\Team(0, $entry->id, '', '', 'A 101', [$userId]));
        $teams->save(new Settings\Team(0, $entry->id, '', $this->txt('demo_tcd_teachers'), 'A 102'));
        $this->prepareEntry($entry);
    }

    public const ID = 'trainerday';

    /** Pages of step 4 that only exist for one way to invite. */
    private const LETTER_PAGES = ['template', 'mapping', 'letters'];
    private const MAIL_PAGES = ['inviteText', 'invite'];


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
     * Module settings in the plugin administration: defaults, mails (cron),
     * data protection and letter templates.
     */
    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array
    {
        return [
            new Config\TrainerDefaultsTab($gui, $plugin),
            new Config\TrainerMailsTab($gui, $plugin),
            new \SchoolAdministration\Config\Gui\PrivacyTab($gui, $plugin),
            new \SchoolAdministration\Config\Gui\LetterTemplatesTab($gui, $plugin, self::ID),
        ];
    }

    /**
     * Before every page: the day takes the students of the object (tab
     * "Schüler*innen", user decision 2026-12-17); never on a locked day.
     * Errors never break the page.
     */
    public function prepareEntry(Entry $entry): void
    {
        global $DIC;
        // the texts of every page of the day: for companies or for parents
        Audience::enter(Audience::ofEntry($DIC->database(), $entry->id));
        $source = new SchoolSource($DIC->database());
        try {
            $source->sync($entry, $this->txt('tcd_school_source'));
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa trainer day student data: ' . $e->getMessage());
        }
    }

    /**
     * One workflow in five numbered steps (main tabs), then "Advanced"
     * with the rarely needed pages: 1. Date (date, times, teams), 2. Data
     * (student data, one letter per), 3. Access (group, booking list, accounts/codes),
     * 4. Letter (template, preview & print), 5. Bookings (overview, list
     * & export). The labels show which steps are done (getTabLabel). The
     * entry settings (title, description) are "Settings › General". All
     * pages of every kind of day; getEntryTabs() takes the ones of a day.
     */
    public function getBackendTabs(): array
    {
        return [
            ModuleTab::withSubTabs('step1', 'step_1', new ModuleTab('date', 'step_1', 'settings')),
            ModuleTab::withSubTabs(
                'step2',
                'step_2',
                new ModuleTab('sources', 'tcd_sub_data', 'sources'),
                new ModuleTab('gaps', 'mng_sub_gaps', 'gaps_show'),
            ),
            ModuleTab::withSubTabs('step3', 'step_3', new ModuleTab('setup', 'step_3', 'bookingSetup')),
            ModuleTab::withSubTabs(
                'step4',
                'step_4',
                new ModuleTab('template', 'tcd_sub_template', 'template'),
                new ModuleTab('mapping', 'tcd_tab_mapping', 'mapping'),
                new ModuleTab('preview', 'tcd_sub_preview', 'letters'),
                new ModuleTab('inviteText', 'tcd_sub_invite_text', 'inviteText'),
                new ModuleTab('invite', 'tcd_sub_invite', 'invite'),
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
                new ModuleTab('entry', 'tcd_sub_entry', 'editEntry'),
                new ModuleTab('recipients', 'tcd_tab_recipients', 'recipients'),
                new ModuleTab('classes', 'tcd_set_classes', 'classes'),
                new ModuleTab('mail', 'tcd_set_mail', 'mail'),
                new ModuleTab('setupAdvanced', 'bks_advanced', 'bookingAdvanced'),
            ),
        ];
    }

    /** The pages of this day: step 4 by letter or by e-mail, "Find gaps" only while the data can change. */
    public function getEntryTabs(\ilSchoolAdministrationEntryGUI $gui): array
    {
        global $DIC;
        $byMail = (new DaySettingsRepository($DIC->database()))->get($gui->getEntry()->id)->byMail();
        $hidden = $byMail ? self::LETTER_PAGES : self::MAIL_PAGES;
        if (!(new DayGapsGui($gui, $this->plugin))->isAvailable()) {
            $hidden[] = 'gaps_show';
        }
        return array_map(static fn(ModuleTab $tab): ModuleTab => ModuleTab::withSubTabs(
            $tab->id,
            $tab->langKey,
            ...array_values(array_filter($tab->subTabs, static fn(ModuleTab $sub): bool => !in_array($sub->command, $hidden, true)))
        ), $this->getBackendTabs());
    }

    public function getTabLabel(\ilSchoolAdministrationEntryGUI $gui, ModuleTab $tab): ?string
    {
        if (preg_match('/^step([1-5])$/', $tab->id, $m) === 1) {
            return (new StepStatus($gui, $this->plugin))->label((int) $m[1]);
        }
        if ($tab->id === 'gaps') {
            $count = (new DayGapsGui($gui, $this->plugin))->count();
            return $this->txt($tab->langKey) . ($count > 0 ? ' (' . $count . ')' : '');
        }
        return null;
    }

    /** Who manages the day starts at the first open step; everybody else sees the view. */
    public function getStartCommand(\ilSchoolAdministrationEntryGUI $gui): ?string
    {
        return $gui->mayWrite() && $gui->mayCommand('settings') ? (new StepStatus($gui, $this->plugin))->startCommand() : null;
    }

    public function getPreviewReturnCommand(): string
    {
        return 'bookingOverview';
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
            in_array($command, DayGapsGui::COMMANDS, true) => 'gaps',
            in_array($command, Gui\DayClassesGui::COMMANDS, true) => 'date',
            in_array($command, InvitationGui::TEXT_COMMANDS, true) => 'inviteText',
            in_array($command, InvitationGui::SEND_COMMANDS, true) => 'invite',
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
     * consultation days for companies in the hub: users with a global role
     * mapped to them in Administration > Roles. Parents only see the day
     * they are invited to (members of its group), as their role may belong
     * to all parents of the school.
     */
    public function isRelevantFor(Entry $entry, int $userId): bool
    {
        global $DIC;
        $db = $DIC->database();
        $forParents = Audience::isParents(Audience::ofEntry($db, $entry->id));
        $roleIds = $forParents ? [] : (new EntityRoleRepository($db))->getRoles(Entity::COMPANIES);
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
            return $members->isAdmin($userId) || $members->isTutor($userId) || ($forParents && $members->isMember($userId));
        }
        return false;
    }

    /** Parents never open a day for companies and the other way round, nor a day they are not invited to. */
    public function mayOpen(Entry $entry, int $userId): bool
    {
        global $DIC;
        $roles = new EntityRoleRepository($DIC->database());
        $external = [...$roles->getRoles(Entity::PARENTS), ...$roles->getRoles(Entity::COMPANIES)];
        return $external === []
            || !$DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($userId, $external)
            || $this->isRelevantFor($entry, $userId);
    }

    /** Invitations of an upcoming day not sent yet, for who manages it (user decision 2026-12-26). */
    public function openSteps(Entry $entry, int $userId): array
    {
        global $DIC;
        if (($entry->eventDate !== null && $entry->eventDate < date('Y-m-d')) || !$this->mayRunCommand($entry, $userId, 'lockDay')) {
            return [];
        }
        $state = new Data\InvitationState($DIC->database());
        if ($state->isSent($entry->id)) {
            return [];
        }
        // other classes that have not agreed yet or declined (user decision 2026-12-26)
        $classes = (new Data\DayClasses($DIC->database()))->byEntry($entry->id);
        $text = [$this->txt('folder_invitations') . ': ' . $state->text($entry->id, $this->plugin)];
        foreach ([Data\DayClasses::ASKED, Data\DayClasses::DECLINED] as $answer) {
            $ids = Data\DayClasses::inState($classes, $answer);
            if ($ids !== []) {
                $text[] = sprintf($this->txt('tcd_cls_step_' . $answer), implode(', ', array_map(static fn(int $id): string => \ilObjSchoolAdministration::lookupClassTitle($id), $ids)));
            }
        }
        return [['date' => (string) $entry->eventDate, 'text' => implode(' · ', $text)]];
    }

    public function overviewDates(Entry $entry): array
    {
        return $entry->eventDate === null ? [] : [['date' => $entry->eventDate, 'time' => '', 'title' => $entry->title]];
    }

    /** In the ILIAS folder: are the invitations sent? (user decision 2026-12-26) */
    public function folderState(Entry $entry): array
    {
        global $DIC;
        return [$this->txt('folder_invitations') => (new Data\InvitationState($DIC->database()))->text($entry->id, $this->plugin)];
    }

    public function isLocked(Entry $entry): bool
    {
        return Settings\DayLock::lockedQuietly($entry->id);
    }

    public function renderLock(\ilSchoolAdministrationEntryGUI $gui): string
    {
        return (new StepStatus($gui, $this->plugin))->lockBox();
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
        $days->delete($entry->id);
        (new Data\DayClasses($db))->deleteEntry($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock($db))->delete($entry->id);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Settings\InvitationLog($db))->delete($entry->id);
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
        (new TeamRepository($db))->copy($from->id, $to->id);
        (new ClassGroupRepository($db))->copy($from->id, $to->id);
    }

    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        global $DIC;
        $this->gui = $gui;
        $this->repo = new SourceRepository($DIC->database());

        // large buttons and fields on a tablet, as in the booking view
        $DIC->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');

        // "Als verschickt markieren": nothing changes any more except rooms and description
        $page = \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::blockedPage($command);
        if ($page !== null && \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($gui->getEntry()->id)) {
            $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $this->plugin->txt('lock_blocked'), true);
            $DIC->ctrl()->redirect($gui, $page);
        }

        // step 4 has other pages by letter than by e-mail (old links, messages)
        $byMail = (new DaySettingsRepository($DIC->database()))->get($gui->getEntry()->id)->byMail();
        if ($byMail && in_array($command, self::LETTER_PAGES, true)) {
            $DIC->ctrl()->redirect($gui, $command === 'letters' ? 'invite' : 'inviteText');
        }
        if (in_array($command, InvitationGui::COMMANDS, true)) {
            if (!$byMail) {
                $DIC->ctrl()->redirect($gui, 'template');
            }
            return (new InvitationGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, DayGapsGui::COMMANDS, true)) {
            return (new DayGapsGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, Gui\DayClassesGui::COMMANDS, true)) {
            return (new Gui\DayClassesGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, SchoolDataGui::COMMANDS, true)) {
            return (new SchoolDataGui($gui, $this->plugin))->execute($command);
        }
        if (in_array($command, MappingGui::COMMANDS, true)) {
            return (new MappingGui($gui, $this->plugin))->execute($command);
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
            : (new SchoolDataGui($gui, $this->plugin))->execute('sources');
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
        // the name of the parents stands in the column of the invitation
        $trainer = Audience::textsForParents() ? [] : ['trainer' => $column->text($this->txt('tcd_trainer'))];
        $table = new ListTable('xsa_tcd_recipients', $this->txt('tcd_tab_recipients'), $trainer + [
            'company' => $column->text($this->txt('tcd_field_company')),
            'email' => $column->text($this->txt('tcd_field_trainer_email')),
            'count' => $column->number($this->txt('tcd_trainee_count')),
            'trainees' => $column->text($this->txt('tcd_trainees'))->withIsSortable(false),
        ], $records);

        return $html . $table->render();
    }

    /**
     * Which column decides who gets one letter ("one letter per", step 2),
     * with a link to step 2; a clear hint if none.
     */
    private function renderGroupHint(?string $groupColumn): string
    {
        global $DIC;
        $f = $DIC->ui()->factory();
        $r = $DIC->ui()->renderer();
        $button = $f->button()->standard($this->txt('tcd_map_open'), $DIC->ctrl()->getLinkTarget($this->gui, 'sources'));
        if ($groupColumn === null) {
            return $r->render($f->messageBox()->failure($this->e($this->txt('tcd_group_missing')))->withButtons([$button]));
        }
        return '<p>' . $this->e(sprintf($this->txt('tcd_group_info'), $groupColumn)) . ' '
            . $r->render($f->link()->standard($this->txt('tcd_map_open'), $DIC->ctrl()->getLinkTarget($this->gui, 'sources'))) . '</p>';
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
            $this->e(implode(', ', $unmatched))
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
