<?php

declare(strict_types=1);

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\TeachersTab;
use SchoolAdministration\School\Gui\AccountsTab;
use SchoolAdministration\School\Gui\ClassListsTab;
use SchoolAdministration\School\Gui\CompaniesTab;
use SchoolAdministration\School\Gui\EventSettingsTab;
use SchoolAdministration\School\Gui\EventsTab;
use SchoolAdministration\School\Gui\GapsTab;
use SchoolAdministration\School\Gui\GridTab;
use SchoolAdministration\School\Gui\LetterTab;
use SchoolAdministration\School\Gui\OfficeTab;
use SchoolAdministration\School\Gui\ParentsTab;
use SchoolAdministration\School\Gui\PollsTab;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\School\Gui\SubjectsTab;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\UI\FormToken;

/**
 * The tabs "Lehrkräfte" and "Schüler*innen" of the School Administration
 * object (user decision 2026-12-17, formerly the tab "Verwaltung"): what
 * all modules of the object share. "Schüler*innen" has one sub tab per
 * task (Übersicht, Daten, Liste einlesen, Lücken finden, Fürs Sekretariat, Ausgeschieden), "Lehrkräfte" the sub tabs
 * Kollegium and Umfragen. Only for the school management, the class teachers and the creator with "write"
 * (SchoolAccess); the other teachers of the Kollegium only see "Umfragen" to vote (user decision 2026-12-17). Commands are "<sub tab>_<action>" like the plugin
 * configuration, so the same tab classes (ConfigTab) work here.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationManageGUI: ilObjSchoolAdministrationGUI
 * @ilCtrl_Calls ilSchoolAdministrationManageGUI: ilRepositorySearchGUI, ilPropertyFormGUI
 */
class ilSchoolAdministrationManageGUI implements ilCtrlSecurityInterface
{
    /** Commands that change data: a link to them carries the ilCtrl token. */
    private const UNSAFE_GET = [
        'teachers_delete', 'teachers_add', 'teachers_classTeacherOn', 'teachers_classTeacherOff',
        'classes_import', 'classes_apply', 'classes_cancel', 'classes_save', 'classes_saveNext',
        'classes_archive', 'classes_restore', 'classes_delete',
        'parents_save', 'parents_saveNext', 'companies_save', 'companies_saveNext', 'companies_salutations',
        'office_markDone', 'office_delete',
        'gaps_take', 'gaps_takeAll', 'gaps_hide', 'gaps_unhide',
        'grid_save', 'grid_apply', 'grid_saveColumns', 'grid_mail', 'grid_archive',
        'accounts_saveSources', 'accounts_confirm', 'accounts_confirmAll', 'accounts_saveChoice', 'accounts_none', 'accounts_unlink',
        'polls_create', 'polls_update', 'polls_invite', 'polls_remind', 'polls_delete', 'polls_vote',
        'events_create', 'events_update', 'events_delete', 'evset_save',
        'subjects_save', 'subjects_take', 'subjects_upload',
        'letter_saveDetails', 'letter_saveUpload', 'letter_remove', 'letter_filedSave', 'letter_filedRemove',
    ];

    public const TAB_TEACHERS = 'staff';
    public const TAB_STUDENTS = 'students';
    public const TAB_SUBJECTS = 'subjects';
    public const TAB_PARENTS = 'parents';
    public const TAB_COMPANIES = 'companies';
    public const TAB_EVENTS = 'events';

    /** Sub tabs of "Lehrkräfte": sub tab id => command */
    private const TEACHER_SUB_TABS = ['kollegium' => 'teachers_show', 'polls' => 'polls_show'];

    /** Sub tabs of "Schüler*innen": sub tab id => command */
    private const STUDENT_SUB_TABS = ['overview' => 'classes_show', 'data' => 'grid_show', 'upload' => 'classes_upload', 'gaps' => 'gaps_show', 'office' => 'office_show', 'accounts' => 'accounts_show', 'archived' => 'classes_archived'];

    private \ILIAS\DI\Container $dic;

    public function __construct(private readonly ilObjSchoolAdministrationGUI $hub)
    {
        global $DIC;
        $this->dic = $DIC;
    }

    public function getUnsafeGetCommands(): array
    {
        return self::UNSAFE_GET;
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    public function getSchoolObjId(): int
    {
        return $this->hub->getModuleObjId();
    }

    public function getSchoolRefId(): int
    {
        return $this->hub->getModuleRefId();
    }

    public static function mayUse(int $refId): bool
    {
        global $DIC;
        return SchoolAccess::mayAdminister($refId, (int) $DIC->user()->getId());
    }

    /**
     * A teacher of the Kollegium with "write" who may not use the tabs:
     * she sees only "Lehrkräfte › Umfragen" to vote.
     */
    public static function mayVote(int $refId, int $objId): bool
    {
        global $DIC;
        $userId = (int) $DIC->user()->getId();
        return (new \SchoolAdministration\Config\TeacherRepository($DIC->database(), $objId))->get($userId) !== null
            && $DIC->access()->checkAccessOfUser($userId, 'write', '', $refId);
    }

    public function executeCommand(): void
    {
        $ctrl = $this->dic->ctrl();
        $tpl = $this->dic->ui()->mainTemplate();
        $plugin = $this->hub->getPluginObject();
        $full = self::mayUse($this->getSchoolRefId());
        if ((string) $ctrl->getNextClass($this) === '') {
            FormToken::check($this, 'teachers_show', $plugin);
        }
        // a change may move dates: the calendar follows at the end of the request
        if ($this->dic->http()->request()->getMethod() === 'POST' || in_array((string) $ctrl->getCmd(), self::UNSAFE_GET, true)) {
            \SchoolAdministration\Calendar\CalendarSync::afterRequest($this->getSchoolObjId());
        }
        if (!$full) {
            [$tab, $act] = array_pad(explode('_', (string) $ctrl->getCmd('polls_show'), 2), 2, 'show');
            if ($tab === 'polls' && in_array($act, PollsTab::VOTER_ACTIONS, true) && self::mayVote($this->getSchoolRefId(), $this->getSchoolObjId())) {
                $this->dic->tabs()->activateTab(self::TAB_TEACHERS);
                $this->dic->tabs()->addSubTab('polls', $plugin->txt('mng_sub_polls'), $ctrl->getLinkTarget($this, 'polls_show'));
                $this->dic->tabs()->activateSubTab('polls');
                $tpl->setContent((new PollsTab($this, $plugin))->execute($act));
                return;
            }
        }
        // tab "Termine": every teacher of the object (user decision 2026-12-18)
        [$tabId] = explode('_', (string) $ctrl->getCmd('teachers_show'), 2);
        if ($tabId === 'events' || $tabId === 'evset') {
            $this->events($tabId, $plugin);
            return;
        }
        if (!$full) {
            $tpl->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $ctrl->redirect($this->hub, 'showContent');
        }
        ReturnTo::remember($this->getSchoolObjId());
        // user autocomplete of the Kollegium form (like adding members in core)
        if (strtolower((string) $ctrl->getNextClass($this)) === strtolower(ilRepositorySearchGUI::class)) {
            $ctrl->forwardCommand(new ilRepositorySearchGUI());
            return;
        }
        // tree of the ILIAS file picker of "Liste einlesen" (only the tree is needed)
        if (strtolower((string) $ctrl->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            // the same tree for "Termine › Einstellungen": a group or course
            $form = \SchoolAdministration\Config\Gui\IliasFilePicker::form($plugin, '', '', '');
            $form->addItem(EventSettingsTab::picker($plugin, $form));
            $ctrl->forwardCommand($form);
            return;
        }

        /** @var list<ConfigTab> $tabs */
        $tabs = [new TeachersTab($this, $plugin), new ClassListsTab($this, $plugin), new OfficeTab($this, $plugin), new GapsTab($this, $plugin), new GridTab($this, $plugin), new PollsTab($this, $plugin), new AccountsTab($this, $plugin), new ParentsTab($this, $plugin), new CompaniesTab($this, $plugin), new LetterTab($this, $plugin), new SubjectsTab($this, $plugin)];
        [$tabId, $action] = array_pad(explode('_', (string) $ctrl->getCmd('teachers_show'), 2), 2, 'show');
        $active = $tabs[0];
        foreach ($tabs as $tab) {
            if ($tab->getId() === $tabId) {
                $active = $tab;
            }
        }
        if ($active->getId() !== $tabId) {
            $action = 'show';
        }

        $tabs = $this->dic->tabs();
        // the filed letters of one student belong to "Schüler*innen"
        $filed = $active instanceof LetterTab && $active->isForStudent();
        if ($filed || $active instanceof ClassListsTab || $active instanceof OfficeTab || $active instanceof GapsTab || $active instanceof GridTab || $active instanceof AccountsTab) {
            $tabs->activateTab(self::TAB_STUDENTS);
            foreach (self::STUDENT_SUB_TABS as $id => $command) {
                $tabs->addSubTab($id, $plugin->txt('mng_sub_' . $id), $ctrl->getLinkTarget($this, $command));
            }
            $tabs->activateSubTab(match (true) {
                $active instanceof OfficeTab => 'office',
                $active instanceof GapsTab => 'gaps',
                $active instanceof GridTab => 'data',
                $active instanceof AccountsTab => 'accounts',
                $filed => 'overview',
                default => ClassListsTab::subTabOf($action),
            });
        } elseif ($active instanceof TeachersTab || $active instanceof PollsTab) {
            $tabs->activateTab(self::TAB_TEACHERS);
            foreach (self::TEACHER_SUB_TABS as $id => $command) {
                $tabs->addSubTab($id, $plugin->txt('mng_sub_' . $id), $ctrl->getLinkTarget($this, $command));
            }
            $tabs->activateSubTab($active instanceof PollsTab ? 'polls' : 'kollegium');
        } else {
            $tabs->activateTab(match (true) {
                $active instanceof ParentsTab => self::TAB_PARENTS,
                $active instanceof CompaniesTab => self::TAB_COMPANIES,
                // "Brief schreiben" belongs to the tab it was opened from
                $active instanceof LetterTab => $active->isForParents() ? self::TAB_PARENTS : self::TAB_COMPANIES,
                $active instanceof SubjectsTab => self::TAB_SUBJECTS,
                default => self::TAB_TEACHERS,
            });
        }
        $content = $active->execute($action);
        $tpl->setContent(ReturnTo::button($this->getSchoolObjId(), $plugin) . $content);
    }

    /** Termine › Termine | Einstellungen (the second only for class teachers and the school management). */
    private function events(string $tabId, ilSchoolAdministrationPlugin $plugin): void
    {
        $ctrl = $this->dic->ctrl();
        $userId = (int) $this->dic->user()->getId();
        [, $action] = array_pad(explode('_', (string) $ctrl->getCmd(), 2), 2, 'show');
        $tabs = $this->dic->tabs();
        $tabs->activateTab(self::TAB_EVENTS);
        $tabs->addSubTab('events', $plugin->txt('mng_sub_events'), $ctrl->getLinkTarget($this, 'events_show'));
        if (EventsTab::mayManage($this->getSchoolRefId(), $this->getSchoolObjId(), $userId)) {
            $tabs->addSubTab('evset', $plugin->txt('mng_sub_evset'), $ctrl->getLinkTarget($this, 'evset_show'));
        }
        $tabs->activateSubTab($tabId);
        $tab = $tabId === 'evset' ? new EventSettingsTab($this, $plugin) : new EventsTab($this, $plugin);
        $this->dic->ui()->mainTemplate()->setContent($tab->execute($action !== '' ? $action : 'show'));
    }
}
