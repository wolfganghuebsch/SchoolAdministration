<?php

declare(strict_types=1);

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Hub\ClassGroups\ClassGroupsGui;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\EntryWorkflow;
use SchoolAdministration\Module\LockableEntry;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\LettersGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SettingsGui;
use SchoolAdministration\UI\ListTable;
use SchoolAdministration\UI\FormToken;

/**
 * View of one module entry inside the hub, with its own tabs and a back
 * link to the hub (like sub items in core, e.g. exercise assignments).
 * The entry is passed as ilCtrl parameter "entry_id".
 *
 * Like an ILIAS course there is one view for everyone ("showEntry").
 * "Write" only adds the button "Manage", which opens the management tabs
 * and "Settings" with a link back to the view. No separate back end.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationEntryGUI: ilObjSchoolAdministrationGUI
 * @ilCtrl_Calls ilSchoolAdministrationEntryGUI: ilPropertyFormGUI, ilRepositorySearchGUI
 */
class ilSchoolAdministrationEntryGUI implements ilCtrlSecurityInterface
{
    /**
     * Commands that change or delete data: a link to them carries the
     * ilCtrl token, a link without (e.g. sent by someone) does nothing.
     */
    private const UNSAFE_GET = [
        'cbNewsOn',
        'absCaseCloseDo', 'absCasePauseDo', 'absCaseResume', 'absResubmitDone', 'absSetAdult',
        'absLetterDeleteDo', 'absLetterCancelDo', 'absStepDeleteDo', 'absAttachDeleteDo',
        'absAccessRemove', 'absArchive', 'absRestore',
        'absAccessAdd', 'absClassSave', 'absColumnsSave', 'absRemindersSave', 'absInitialsSave', 'absNextGo', 'absResubmitSave',
        'absLetterCreate', 'absLetterUpdate', 'absLetterInputs', 'absLetterSave', 'absLetterSentSave', 'absLetterNoteSave', 'absStepCreate', 'absStepUpdate',
        // Brief schreiben
        'absWriteAge', 'absCaseFor', 'letter_saveDetails', 'letter_saveUpload', 'letter_remove', 'letter_filedSave', 'letter_filedRemove',
        // trainer consultation day (also those normally posted: a GET to them needs the token too)
        'saveEntry',
        'askClasses', 'askClassAgain', 'dropClass', 'saveTeamsClasses',
        'saveLetterGroup', 'saveMapping', 'confirmMapping',
        'saveBookingSetup', 'applyBookingSetup', 'accountAction', 'deleteAccounts', 'deletePool', 'saveBookingAdvanced',
        'grantPathAccess', 'restoreBookingGroup', 'refreshAccounts', 'takeFoundAccounts',
        'selectTemplate', 'uploadTemplate', 'addTemplateFile', 'rereadTemplate', 'deleteTemplate',
        'printLetters', 'printLettersDoc', 'reprintLetters', 'lockDay', 'unlockDay', 'createMissingAccess',
        'saveDay', 'saveRooms', 'saveTeam', 'saveTeams', 'saveTeamsNext', 'deleteTeam', 'moveTeamUp', 'moveTeamDown', 'saveMail',
        'gaps_take', 'gaps_takeAll', 'gaps_hide', 'gaps_unhide', 'classes_save', 'classes_saveNext', 'companies_save', 'companies_saveNext', 'companies_salutations', 'parents_save', 'parents_saveNext',
        'inviteSend', 'saveInviteText',
        'reminderSend', 'saveReminderText', 'saveClasses', 'saveClass',
        'confirmBookSlot', 'confirmCancelBooking',
        // Notenabfrage
        'grdSave', 'grdStart', 'grdSetupSave', 'grdTeachersSave', 'grdInvite', 'grdRemind',
        'sbmSave', 'sbmRemind', 'sbmSetupSave',
        // Klassenbuch
        'cbSave', 'cbAuto', 'cbExcuseAuto', 'cbSetupSave', 'cbBackupMail', 'cbBackupOff', 'cbBackupPassword', 'cbTimetableSave', 'cbTimetableUpload',
        'cbMaterialAdd', 'cbMaterialFromAdd', 'cbMaterialRecent', 'cbMaterialRemove', 'cbMaterialTaskAdd',
        'grdTemplateRenameSave', 'grdTemplateDelete',
        // Gefährdung der Versetzung
        'prSave', 'prSetupSave', 'prSubjectsSave', 'prSubjectsSaveTemplate', 'prTemplateNewSave', 'prTemplateRenameSave', 'prTemplateDelete',
        'prLetterSave', 'prLetterReset', 'prInitialsSave', 'prSentDo', 'prReturned', 'prReturnedSave',
        'prSubjectsUpload', 'prTrackSave', 'prLettersTrackSave', 'prAdultsSave',
    ];

    public const PARAM_ENTRY = 'entry_id';
    /** Namespace of the row actions of the hub's entry table. */
    public const NS_ENTRIES = 'xsa_entry';

    private const TAB_SETTINGS = 'entry_settings';
    /** Session key of the trainer preview ("Ausbilder-Ansicht"), per entry, like the core member view. */
    private const PREVIEW_SESSION = 'xsa_trainer_preview';

    private \ILIAS\DI\Container $dic;
    private ilCtrlInterface $ctrl;
    private ilTabsGUI $tabs;
    private ?Entry $entry = null;

    public function __construct(private readonly ilObjSchoolAdministrationGUI $hub)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->ctrl = $DIC->ctrl();
        $this->tabs = $DIC->tabs();
    }

    public function getUnsafeGetCommands(): array
    {
        return self::UNSAFE_GET;
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    public function executeCommand(): void
    {
        $entry = $this->resolveEntry();
        if ($entry === null) {
            $this->tpl()->setOnScreenMessage('failure', $this->txt('entry_not_found'), true);
            $this->ctrl->redirect($this->hub, 'showContent');
        }
        $this->entry = $entry;
        // back in an entry: the way back of "Schüler*innen" and "Lehrkräfte" is used up
        \SchoolAdministration\School\Gui\ReturnTo::forget();
        // sensitive modules: "write" AND the module's own check, on every command
        $protected = $this->getModule() instanceof ProtectedEntries;
        if ($protected && (!$this->mayWrite() || !$this->getModule()->mayAccess($entry, $this->dic->user()->getId()))) {
            $this->tpl()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->ctrl->redirect($this->hub, 'showContent');
        }
        if ($this->getModule() instanceof \SchoolAdministration\Module\EntryAudience && !$this->mayWrite()
            && !$this->getModule()->mayOpen($entry, $this->dic->user()->getId())) {
            $this->tpl()->setOnScreenMessage('failure', $this->dic->language()->txt('msg_no_perm_read'), true);
            $this->ctrl->redirect($this->hub, 'showContent');
        }
        // offline entries are only for users with "write", like core objects
        if (!$entry->online) {
            if (!$this->mayWrite()) {
                $this->tpl()->setOnScreenMessage('failure', $this->dic->language()->txt('msg_no_perm_read'), true);
                $this->ctrl->redirect($this->hub, 'showContent');
            }
            $this->tpl()->setAlertProperties([[
                'alert' => true,
                'property' => $this->dic->language()->txt('status'),
                'value' => $this->dic->language()->txt('offline'),
            ]]);
        }
        $this->ctrl->setParameter($this, self::PARAM_ENTRY, $entry->id);
        // a change may move dates: the calendar follows at the end of the request
        if ($this->dic->http()->request()->getMethod() === 'POST' || in_array((string) $this->ctrl->getCmd(), self::UNSAFE_GET, true)) {
            \SchoolAdministration\Calendar\CalendarSync::afterRequest($entry->objId);
        }
        $module = $this->getModule();
        // the mouse wheel over a form field scrolls the page and never changes a value
        $this->tpl()->addJavaScript($this->getPlugin()->getDirectory() . '/js/wheel.js');

        $this->tabs->clearTargets();
        $this->tpl()->setTitle(\SchoolAdministration\UI\Html::e($entry->title));
        $this->tpl()->setDescription($this->txt($module->getTitleLangKey()) . ($entry->description !== '' ? ' – ' . \SchoolAdministration\UI\Html::e($entry->description) : ''));

        if (!ModuleRegistry::isEnabled($module->getId())) {
            $this->tpl()->setContent($this->render($this->ui()->messageBox()->info($this->txt('module_disabled'))));
            return;
        }
        if ($module instanceof \SchoolAdministration\Module\EntryPreparation) {
            $module->prepareEntry($entry);
        }

        // async requests of the repository tree pickers (home category, data files, class groups)
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            $this->requireWrite();
            $query = $this->dic->http()->wrapper()->query();
            $postvar = $query->has('postvar') ? $query->retrieve('postvar', $this->dic->refinery()->kindlyTo()->string()) : '';
            $this->ctrl->forwardCommand(match ($postvar) {
                BookingSetupGui::CAT_POSTVAR => (new BookingSetupGui($this, $this->getPlugin()))->buildForm(),
                LettersGui::FILE_POSTVAR => (new LettersGui($this, $this->getPlugin()))->fileForm(),
                // ILIAS file of a sheet (module Abgaben): only the tree is needed
                \SchoolAdministration\Config\Gui\IliasFilePicker::POSTVAR => \SchoolAdministration\Config\Gui\IliasFilePicker::form($this->getPlugin(), '', '', ''),
                \SchoolAdministration\Modules\ClassBook\Gui\MaterialGui::POSTVAR => \SchoolAdministration\Modules\ClassBook\Gui\MaterialGui::pickerForm($this->getPlugin(), $entry->objId),
                default => (new ClassGroupsGui($this))->buildForm(),
            });
            return;
        }

        // async uploads of the "Anlagen" field of an Absentismus procedure (after the checks above)
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationAttachmentUploadGUI::class)) {
            $this->requireWrite();
            if (!$module instanceof ProtectedEntries) {
                $this->ctrl->redirect($this->hub, 'showContent');
            }
            $this->ctrl->forwardCommand(new ilSchoolAdministrationAttachmentUploadGUI());
            return;
        }

        // user autocomplete of the team form (like ilPermissionGUI > owner)
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilRepositorySearchGUI::class)) {
            $this->requireWrite();
            $this->ctrl->forwardCommand(new ilRepositorySearchGUI());
            return;
        }

        $cmd = (string) $this->ctrl->getCmd('showEntry');
        FormToken::check($this, 'showEntry', $this->getPlugin());
        // commands of the view for everyone with "read" (e.g. book an appointment)
        if (in_array($cmd, $module->getViewCommands(), true)) {
            $this->tabs->setBackTarget($this->txt('entry_back_to_view'), $this->ctrl->getLinkTarget($this, 'showEntry'));
            $this->tpl()->setContent($module->executeViewCommand($this, $cmd));
            return;
        }
        // trainer preview: switched on and off by users with "write" (like the core member view)
        if ($cmd === 'startPreview' || $cmd === 'endPreview') {
            $this->requireWrite();
            $this->setPreview($cmd === 'startPreview');
            $this->ctrl->redirect($this, $cmd === 'endPreview' && $module instanceof EntryWorkflow ? $module->getPreviewReturnCommand() : 'showEntry');
        }
        // workflow: who manages the entry goes on at the first open step
        if ($cmd === 'showEntry' && $module instanceof EntryWorkflow && !$this->isPreview()) {
            $start = $module->getStartCommand($this);
            if ($start !== null) {
                $this->ctrl->redirect($this, $start);
            }
        }
        // sensitive modules have no view: the entry opens with its first tab
        if ($cmd === 'showEntry' && $module instanceof ProtectedEntries && $module->getBackendTabs() !== []) {
            $this->ctrl->redirect($this, $module->getBackendTabs()[0]->command);
        }
        if ($cmd === 'showEntry') {
            $preview = $this->isPreview();
            if ($preview) {
                $this->tpl()->setContent($this->previewBar() . $module->renderView($this));
                return;
            }
            // readers with one current day come straight here: no way back into a loop
            if ($this->mayWrite()) {
                $this->tabs->setBackTarget($this->txt('entry_back'), $this->ctrl->getLinkTarget($this->hub, 'showContent'));
                // "Manage" opens the first tab the person's level allows (none: no button)
                $first = null;
                foreach ($module->getBackendTabs() as $tab) {
                    if ($this->mayCommand($tab->command)) {
                        $first = $tab->command;
                        break;
                    }
                }
                $first ??= $this->mayCommand('editEntry') ? 'editEntry' : null;
                if ($first !== null) {
                    $this->dic->toolbar()->addComponent($this->ui()->button()->primary(
                        $this->txt('entry_manage'),
                        $this->ctrl->getLinkTarget($this, $first)
                    ));
                }
                if (!$module instanceof ProtectedEntries) {
                    $this->dic->toolbar()->addComponent($this->ui()->button()->standard(
                        $this->txt('preview_start'),
                        $this->ctrl->getLinkTarget($this, 'startPreview')
                    ));
                }
            }
            $this->tpl()->setContent($module->renderView($this));
            return;
        }

        // management: write only, and the level of Verwaltung › Rechte
        $this->requireWrite();
        if (!$this->mayCommand($cmd)) {
            $this->tpl()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->ctrl->redirect($this, 'showEntry');
        }
        if ($module instanceof ProtectedEntries) {
            // back always to the entry's start page (first tab); only from there to the hub list
            $tabs = $module->getBackendTabs();
            if ($tabs !== [] && $cmd !== $tabs[0]->command) {
                $this->tabs->setBackTarget($this->txt('entry_back_to_start'), $this->ctrl->getLinkTarget($this, $tabs[0]->command));
            } else {
                $this->tabs->setBackTarget($this->txt('entry_back'), $this->ctrl->getLinkTarget($this->hub, 'showContent'));
            }
        } elseif ($module instanceof EntryWorkflow && $module->getStartCommand($this) !== null) {
            // there is no view for these persons: back to the object
            $this->tabs->setBackTarget($this->txt('entry_back_to_class'), $this->ctrl->getLinkTarget($this->hub, 'showContent'));
        } else {
            $this->tabs->setBackTarget($this->txt('entry_back_to_view'), $this->ctrl->getLinkTarget($this, 'showEntry'));
        }
        $this->addTabs($module);
        switch ($cmd) {
            case 'editEntry':
            case 'saveEntry':
                if ($this->moduleHasSettings($module)) {
                    $this->activateModuleTab($module, $cmd);
                } else {
                    $this->tabs->activateTab(self::TAB_SETTINGS);
                }
                $this->tpl()->setContent($cmd === 'saveEntry' ? $this->saveEntry() : $this->lockBox() . $this->render($this->entryForm()));
                return;
            default:
                $this->activateModuleTab($module, $cmd);
                $this->tpl()->setContent($module->executeCommand($this, $cmd));
        }
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    public function getModule(): ModuleInterface
    {
        return ModuleRegistry::get($this->entry->module, $this->getPlugin());
    }

    public function getPlugin(): ilSchoolAdministrationPlugin
    {
        return $this->hub->getPluginObject();
    }

    /** Ref id of the hub object (permissions are checked on it). */
    public function getRefId(): int
    {
        return $this->hub->getModuleRefId();
    }

    /** Obj id of the hub object (its student data, see ilSchoolAdministrationManageGUI). */
    public function getSchoolObjId(): int
    {
        return $this->hub->getModuleObjId();
    }

    public function mayWrite(): bool
    {
        return $this->dic->access()->checkAccess('write', '', $this->getRefId());
    }

    /**
     * Trainer preview ("Ausbilder-Ansicht") of this entry is on: the view
     * shows what trainers see, without "Manage" and staff tabs; booking
     * and cancelling only show the confirmation, nothing is saved.
     */
    public function isPreview(): bool
    {
        $entries = ilSession::get(self::PREVIEW_SESSION);
        return $this->entry !== null && is_array($entries) && isset($entries[$this->entry->id]) && $this->mayWrite();
    }

    private function setPreview(bool $on): void
    {
        $entries = ilSession::get(self::PREVIEW_SESSION);
        $entries = is_array($entries) ? $entries : [];
        if ($on) {
            $entries[$this->entry->id] = true;
        } else {
            unset($entries[$this->entry->id]);
        }
        ilSession::set(self::PREVIEW_SESSION, $entries);
    }

    /** Notice on top of the preview with the button to end it. */
    private function previewBar(): string
    {
        return $this->render($this->ui()->messageBox()->info($this->txt('preview_active'))->withButtons([
            $this->ui()->button()->standard($this->txt('preview_end'), $this->ctrl->getLinkTarget($this, 'endPreview')),
        ]));
    }

    /**
     * The module may refuse a management command per entry and person (e.g.
     * Notenabfrage: only the creator sets up). On top of "write".
     */
    public function mayCommand(string $command): bool
    {
        $module = $this->getModule();
        return !$module instanceof \SchoolAdministration\Module\EntryCommandGate
            || $module->mayRunCommand($this->getEntry(), (int) $this->dic->user()->getId(), $command);
    }

    public function requireWrite(): void
    {
        if (!$this->mayWrite()) {
            $this->tpl()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->ctrl->redirect($this->hub, 'showContent');
        }
    }

    /**
     * Management tabs in workflow order and "Settings" last (write only).
     * Every main tab opens its first sub tab.
     */
    private function addTabs(ModuleInterface $module): void
    {
        foreach ($this->tabsOf($module) as $tab) {
            // a tab opens its first sub tab the person's level allows
            $command = null;
            foreach ($tab->subTabs !== [] ? $tab->subTabs : [$tab] as $subTab) {
                if ($this->mayCommand($subTab->command)) {
                    $command = $subTab->command;
                    break;
                }
            }
            if ($command !== null) {
                $this->tabs->addTab($tab->id, $this->tabLabel($module, $tab), $this->ctrl->getLinkTarget($this, $command));
            }
        }
        if (!$this->moduleHasSettings($module) && $this->mayCommand('editEntry')) {
            $this->tabs->addTab(self::TAB_SETTINGS, $this->dic->language()->txt('settings'), $this->ctrl->getLinkTarget($this, 'editEntry'));
        }
    }

    /** @return list<\SchoolAdministration\Module\ModuleTab> */
    private function tabsOf(ModuleInterface $module): array
    {
        return $module instanceof EntryWorkflow ? $module->getEntryTabs($this) : $module->getBackendTabs();
    }

    private function tabLabel(ModuleInterface $module, \SchoolAdministration\Module\ModuleTab $tab): string
    {
        return ($module instanceof EntryWorkflow ? $module->getTabLabel($this, $tab) : null) ?? $this->txt($tab->langKey);
    }

    /** The module shows the entry settings as one of its sub tabs (e.g. "Advanced › Settings"). */
    private function moduleHasSettings(ModuleInterface $module): bool
    {
        foreach ($module->getBackendTabs() as $tab) {
            // a module tab "settings" holds title etc. itself (e.g. Absentismus: class name)
            if ($tab->id === 'settings') {
                return true;
            }
            foreach ($tab->subTabs as $subTab) {
                if ($subTab->command === 'editEntry') {
                    return true;
                }
            }
        }
        return false;
    }

    /** Highlights the tab of a command and shows the sub tabs of that tab (ilTabsGUI::addSubTab). */
    private function activateModuleTab(ModuleInterface $module, string $cmd): void
    {
        $tabId = $module->getActiveTabId($cmd);
        $this->tabs->activateTab($tabId);
        foreach ($this->tabsOf($module) as $tab) {
            // a step with a single page shows no sub tab bar
            if ($tab->id !== $tabId || count($tab->subTabs) < 2) {
                continue;
            }
            foreach ($tab->subTabs as $subTab) {
                if ($this->mayCommand($subTab->command)) {
                    $this->tabs->addSubTab($subTab->id, $this->tabLabel($module, $subTab), $this->ctrl->getLinkTarget($this, $subTab->command));
                }
            }
            $this->tabs->activateSubTab((string) $module->getActiveSubTabId($cmd));
        }
    }

    // ---------------------------------------------------------------------
    // Tab "Settings": title and description of the entry (the date is in
    // the module's tabs, e.g. "Consultation day > Date")
    // ---------------------------------------------------------------------

    /** The entry is locked ("Als verschickt markieren"): only its description stays open. */
    private function isLocked(): bool
    {
        $module = $this->getModule();
        return $module instanceof LockableEntry && $module->isLocked($this->entry);
    }

    private function lockBox(): string
    {
        $module = $this->getModule();
        return $module instanceof LockableEntry ? $module->renderLock($this) : '';
    }

    private function entryForm(): StandardForm
    {
        $locked = $this->isLocked();
        $field = $this->ui()->input()->field();
        $inputs = [
            'title' => $field->text($this->dic->language()->txt('title'), $this->txt('entry_title_info'))
                ->withRequired(true)
                ->withMaxLength(255)
                ->withDisabled($locked)
                ->withValue($this->entry->title),
            'description' => $field->textarea($this->dic->language()->txt('description'), $this->txt('entry_description_info'))
                ->withValue($this->entry->description),
            'online' => $field->checkbox($this->dic->language()->txt('online'), $this->txt('entry_online_info'))
                // going online stays possible, else nobody could book
                ->withDisabled($locked && $this->entry->online)
                ->withValue($this->entry->online),
        ];
        return $this->ui()->input()->container()->form()->standard(
            $this->ctrl->getFormAction($this, 'saveEntry'),
            ['general' => $field->section($inputs, $this->txt('settings_general'), $this->txt('entry_general_info'))]
        );
    }

    private function saveEntry(): string
    {
        $form = $this->entryForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->lockBox() . $this->render($form);
        }
        $general = $data['general'];
        $locked = $this->isLocked();
        if (!$locked) {
            $this->entry->title = trim((string) $general['title']);
        }
        $this->entry->description = trim((string) ($general['description'] ?? ''));
        $this->entry->online = ($locked && $this->entry->online) || (bool) ($general['online'] ?? false);
        (new EntryRepository($this->dic->database()))->update($this->entry);
        $this->tpl()->setOnScreenMessage('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->ctrl->redirect($this, 'editEntry');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** Entry from "entry_id", or from a row action of the hub's entry table. */
    private function resolveEntry(): ?Entry
    {
        $query = $this->dic->http()->wrapper()->query();
        $id = $query->has(self::PARAM_ENTRY)
            ? $query->retrieve(self::PARAM_ENTRY, $this->dic->refinery()->kindlyTo()->int())
            : ListTable::getRequestedId(self::NS_ENTRIES);
        return (new EntryRepository($this->dic->database()))->get($id, $this->hub->getModuleObjId());
    }

    private function txt(string $key): string
    {
        return $this->getPlugin()->txt($key);
    }

    private function ui(): \ILIAS\UI\Factory
    {
        return $this->dic->ui()->factory();
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function tpl(): ilGlobalTemplateInterface
    {
        return $this->dic->ui()->mainTemplate();
    }
}
