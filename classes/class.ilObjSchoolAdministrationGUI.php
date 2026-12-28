<?php

declare(strict_types=1);

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Feedback\Gui\FeedbackButton;
use SchoolAdministration\Feedback\Gui\FeedbackPage;
use SchoolAdministration\Help\Gui\HelpPage;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Hub\Gui\GroupFrame;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\GuestDays;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\GuestDayPage;
use SchoolAdministration\UI\ListTable;

/**
 * The School Administration object is a hub (usually one per school or
 * department). Its content is a list of module entries; each entry is
 * opened in ilSchoolAdministrationEntryGUI.
 *
 * @ilCtrl_isCalledBy ilObjSchoolAdministrationGUI: ilRepositoryGUI, ilAdministrationGUI, ilObjPluginDispatchGUI
 * @ilCtrl_Calls ilObjSchoolAdministrationGUI: ilPermissionGUI, ilInfoScreenGUI, ilObjectCopyGUI, ilCommonActionDispatcherGUI, ilSchoolAdministrationEntryGUI, ilSchoolAdministrationManageGUI
 */
class ilObjSchoolAdministrationGUI extends ilObjectPluginGUI implements ilCtrlSecurityInterface
{
    private const CMD_SHOW_CONTENT = 'showContent';
    private const CMD_EDIT_PROPERTIES = 'editProperties';
    private const CMD_SAVE_PROPERTIES = 'saveProperties';
    private const TAB_CONTENT = 'content';
    private const TAB_OVERVIEW = 'overview';
    private const TAB_SETTINGS = 'settings';

    /** Name of the opened module for "Idee oder Problem?", '' on the pages of the object itself, null: no button. */
    private ?string $feedbackArea = '';
    /** Id of the opened module for "Hilfe", '' on the pages of the object itself. */
    private string $helpModule = '';

    /** Deleting an entry only through the confirmation form (ilCtrl checks the token). */
    public function getUnsafeGetCommands(): array
    {
        return ['deleteEntry', 'fillDemo', 'clearDemo', 'sumMoveLeft', ...GuestDayPage::UNSAFE];
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    /** Link of a mail: "xsa_<ref id>_day<entry id>" opens the question about a consultation day of another class. */
    public static function _goto(array $a_target): void
    {
        global $DIC;
        if (preg_match('/^(\d+)_+day(\d+)$/', (string) $a_target[0], $m) === 1 && $DIC->access()->checkAccess('read', '', (int) $m[1])) {
            $ctrl = $DIC->ctrl();
            $ctrl->setTargetScript('ilias.php');
            $ctrl->setParameterByClass(self::class, 'ref_id', (int) $m[1]);
            $ctrl->setParameterByClass(self::class, GuestDayPage::PARAM_DAY, (int) $m[2]);
            $ctrl->redirectByClass([ilObjPluginDispatchGUI::class, self::class], 'guestDay');
        }
        parent::_goto($a_target);
    }

    final public function getType(): string
    {
        return ilSchoolAdministrationPlugin::ID;
    }

    public function getAfterCreationCmd(): string
    {
        return self::CMD_SHOW_CONTENT;
    }

    public function getStandardCmd(): string
    {
        return 'showOverview';
    }

    public function performCommand(string $cmd): void
    {
        $this->run($cmd);
        // "Idee oder Problem?" on every page, once its tabs are known
        if ($this->feedbackArea !== null && !in_array($cmd, [FeedbackPage::CMD_SHOW, FeedbackPage::CMD_SEND, FeedbackButton::CMD_HELP], true)) {
            (new FeedbackButton($this, $this->plugin))->show($this->feedbackArea, $this->helpModule);
        }
        $this->frame()?->apply($this->ctrl->getLinkTarget($this, 'showOverview'), $this->inEntry());
    }

    /** @var array{?GroupFrame}|null asked once per request */
    private ?array $frame = null;

    /** The object is shown as a part of its group (user decision 2026-12-27), null: as in the repository. */
    private function frame(): ?GroupFrame
    {
        if ($this->getCreationMode() || !$this->object instanceof ilObjSchoolAdministration) {
            return null;
        }
        return ($this->frame ??= [GroupFrame::of($this->getModuleObjId(), $this->getPluginObject())])[0];
    }

    private function inEntry(): bool
    {
        return strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationEntryGUI::class);
    }

    protected function setLocator(): void
    {
        $frame = $this->frame();
        if ($frame === null) {
            parent::setLocator();
            return;
        }
        $frame->showLocator($this->ctrl->getLinkTarget($this, 'showOverview'));
        // the core pages of the object (permissions) do not come to performCommand()
        $frame->showTitle();
    }

    private function run(string $cmd): void
    {
        $this->setTitleAndDescription();
        // deleting an entry or renaming the group moves dates: the calendar follows at the end of the request
        if ($this->request->getMethod() === 'POST' || in_array($cmd, $this->getUnsafeGetCommands(), true)) {
            \SchoolAdministration\Calendar\CalendarSync::afterRequest((int) $this->object->getId());
        }

        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationEntryGUI::class)) {
            $this->checkPermission('read');
            $entryGui = new ilSchoolAdministrationEntryGUI($this);
            $this->ctrl->forwardCommand($entryGui);
            // the trainer preview shows exactly what trainers see
            $this->feedbackArea = $entryGui->isPreview() ? null : $this->txt($entryGui->getModule()->getTitleLangKey());
            $this->helpModule = $entryGui->getModule()->getId();
            $this->frame()?->addToLocator($entryGui->getEntry()->title, $this->ctrl->getLinkTarget($entryGui, 'showEntry'));
            return;
        }
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationManageGUI::class)) {
            $this->checkPermission('write');
            $this->ctrl->forwardCommand(new ilSchoolAdministrationManageGUI($this));
            return;
        }

        switch ($cmd) {
            case self::CMD_EDIT_PROPERTIES:
            case self::CMD_SAVE_PROPERTIES:
                $this->checkPermission('write');
                if (!$this->mayChangeSettings()) {
                    $this->tpl->setOnScreenMessage('failure', $this->lng->txt('permission_denied'), true);
                    $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
                }
                $this->tabs->activateTab(self::TAB_SETTINGS);
                $this->settingsSubTabs();
                $this->$cmd();
                break;
                $this->checkPermission('write');
                if (!ilSchoolAdministrationManageGUI::mayUse((int) $this->object->getRefId())) {
                    $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
                }
                $this->tabs->activateTab(self::TAB_SETTINGS);
                $this->$cmd();
                break;
            case 'fillDemo':
            case 'confirmClearDemo':
            case 'clearDemo':
                $this->checkPermission('write');
                if (!ilSchoolAdministrationManageGUI::mayUse((int) $this->object->getRefId())) {
                    $this->ctrl->redirect($this, self::CMD_EDIT_PROPERTIES);
                }
                $this->tabs->activateTab(self::TAB_SETTINGS);
                $this->$cmd();
                break;
            case \SchoolAdministration\School\Gui\TrackChoice::CMD:
                $this->checkPermission('read');
                \SchoolAdministration\School\Gui\TrackChoice::save($this, $this->plugin, (int) $this->object->getRefId());
            case 'addEntry':
            case 'createEntry':
            case 'confirmDeleteEntry':
            case 'deleteEntry':
                $this->checkPermission('write');
                $this->tabs->activateTab(self::TAB_CONTENT);
                $this->$cmd();
                break;
            case 'showOverview':
            case 'editOffices':
            case 'saveOffices':
            case 'mailParentReps':
            case 'mailSpeakers':
                $this->checkPermission('read');
                \SchoolAdministration\School\Gui\ReturnTo::forget();
                // the start page of the teachers (user decision 2026-12-18); everybody else gets the content
                if (!$this->mayOverview()) {
                    $this->showContent();
                    break;
                }
                $this->overviewSubTabs('overview');
                $this->tpl->setContent((new \SchoolAdministration\School\Gui\OverviewPage($this, $this->plugin))->execute($cmd));
                break;
            case 'showSummary':
            case 'saveSummary':
            case 'sumColumns':
            case 'sumAddCol':
            case 'sumCreateCol':
            case 'sumEditCol':
            case 'sumUpdateCol':
            case 'sumMoveLeft':
            case 'sumConfirmDelete':
            case 'sumDelete':
                $this->checkPermission('read');
                if (!$this->mayOverview()) {
                    $this->showContent();
                    break;
                }
                $this->overviewSubTabs('summary');
                $this->tpl->setContent((new \SchoolAdministration\School\Gui\SummaryPage($this, $this->plugin))->execute($cmd));
                break;
            // a consultation day of another class (user decision 2026-12-26)
            case 'guestDay':
            case 'guestAccept':
            case 'guestDecline':
            case 'guestConfirmLeave':
            case 'guestLeave':
                $this->checkPermission('read');
                if (!$this->mayOverview() || !ModuleRegistry::isEnabled(\SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule::ID)) {
                    $this->showContent();
                    break;
                }
                $this->tabs->activateTab(self::TAB_CONTENT);
                $this->tpl->setContent((new GuestDayPage($this, $this->plugin))->execute($cmd));
                break;
            case FeedbackButton::CMD_HELP:
                $this->checkPermission('read');
                if (!FeedbackButton::mayUse($this->getModuleRefId(), $this->getModuleObjId(), (int) $this->user->getId())) {
                    $this->showContent();
                    break;
                }
                $this->tpl->setContent((new HelpPage($this, $cmd, $this->plugin, false))->render($this->ctrl->getLinkTarget($this, $this->getStandardCmd())));
                break;
            case FeedbackPage::CMD_SHOW:
            case FeedbackPage::CMD_SEND:
                $this->checkPermission('read');
                $this->tpl->setContent((new FeedbackPage($this, $this->plugin))->execute($cmd));
                break;
            case self::CMD_SHOW_CONTENT:
            default:
                $this->checkPermission('read');
                \SchoolAdministration\School\Gui\ReturnTo::forget();
                $this->showContent();
                break;
        }
    }

    /** Übersicht › Übersicht | Zusammenfassung */
    private function overviewSubTabs(string $active): void
    {
        $this->tabs->activateTab(self::TAB_OVERVIEW);
        $this->tabs->addSubTab('overview', $this->txt('ov_tab'), $this->ctrl->getLinkTarget($this, 'showOverview'));
        $this->tabs->addSubTab('summary', $this->txt('ov_sub_summary'), $this->ctrl->getLinkTarget($this, 'showSummary'));
        $this->tabs->activateSubTab($active);
    }

    /** "Übersicht": for every teacher of the object (who sees "Termine"). */
    private function mayOverview(): bool
    {
        return \SchoolAdministration\School\Gui\EventsTab::mayEnter((int) $this->object->getRefId(), $this->getModuleObjId(), (int) $this->user->getId());
    }

    /** Tab order like core objects: Overview, Content, Info, Settings, Permissions. */
    protected function setTabs(): void
    {
        // the core pages of the object do not come to performCommand()
        $corePage = match (strtolower((string) $this->ctrl->getNextClass($this))) {
            strtolower(ilInfoScreenGUI::class) => 'info_short',
            strtolower(ilPermissionGUI::class) => 'perm_settings',
            default => null,
        };
        if ($corePage !== null) {
            (new FeedbackButton($this, $this->plugin))->show($this->lng->txt($corePage));
        }
        $frame = $this->frame();
        if ($frame !== null && $corePage !== null) {
            // the core page brings its own sub tabs: only the way back beside it
            $this->tabs->setBackTarget($this->lng->txt('back'), $this->ctrl->getLinkTarget($this, $corePage === 'info_short' ? 'showOverview' : self::CMD_EDIT_PROPERTIES));
            $corePage === 'info_short' ? $this->addInfoTab() : $this->addPermissionTab();
            $this->tabs->setForcePresentationOfSingleTab(true);
            return;
        }
        // seen from outside the group: back to the group (user decision 2026-12-26)
        $group = $frame !== null ? 0 : \SchoolAdministration\School\Staff::groupOf($this->getModuleObjId());
        if ($group > 0 && \SchoolAdministration\Hub\GroupStaff::isGroup($group) && $this->access->checkAccess('read', '', $group)) {
            $this->tabs->setBackTarget(
                sprintf($this->txt('grp_back'), ilObject::_lookupTitle(ilObject::_lookupObjId($group))),
                ilLink::_getLink($group)
            );
        }
        if ($this->mayOverview()) {
            $this->tabs->addTab(self::TAB_OVERVIEW, $this->txt('ov_tab'), $this->ctrl->getLinkTarget($this, 'showOverview'));
        }
        if ($this->access->checkAccess('read', '', $this->object->getRefId())) {
            $this->tabs->addTab(
                self::TAB_CONTENT,
                $this->txt('content'),
                $this->ctrl->getLinkTarget($this, self::CMD_SHOW_CONTENT)
            );
        }
        // "Termine": every teacher of the object (user decision 2026-12-18)
        if ($this->mayOverview()) {
            $this->tabs->addTab(
                ilSchoolAdministrationManageGUI::TAB_EVENTS,
                $this->txt('mng_tab_events'),
                $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'events_show')
            );
        }
        $this->addInfoTab();
        // "Lehrkräfte" and "Schüler*innen": shared by all modules (user decision 2026-12-17, formerly "Verwaltung")
        $manage = ilSchoolAdministrationManageGUI::mayUse((int) $this->object->getRefId());
        if (!$manage && ilSchoolAdministrationManageGUI::mayVote((int) $this->object->getRefId(), $this->getModuleObjId())) {
            // the other teachers of the Kollegium: only the polls (user decision 2026-12-17)
            $this->tabs->addTab(
                ilSchoolAdministrationManageGUI::TAB_TEACHERS,
                $this->txt('mng_tab_teachers'),
                $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'polls_show')
            );
        }
        if ($manage) {
            $this->tabs->addTab(
                ilSchoolAdministrationManageGUI::TAB_TEACHERS,
                $this->txt('mng_tab_teachers'),
                $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'teachers_show')
            );
            $this->tabs->addTab(
                ilSchoolAdministrationManageGUI::TAB_STUDENTS,
                $this->txt('mng_tab_classes'),
                $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'classes_show')
            );
            // the subjects of the class, once for all modules (user decision 2026-12-27)
            $this->tabs->addTab(
                ilSchoolAdministrationManageGUI::TAB_SUBJECTS,
                $this->txt('mng_tab_subjects'),
                $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'subjects_show')
            );
            // "Eltern" and "Betriebe" only if the students' records have some
            $students = (new \SchoolAdministration\School\ClassData($GLOBALS['DIC']->database(), $this->getModuleObjId()))->students();
            if (\SchoolAdministration\School\Contacts::parents($students) !== []) {
                $this->tabs->addTab(
                    ilSchoolAdministrationManageGUI::TAB_PARENTS,
                    $this->txt('mng_tab_parents'),
                    $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'parents_show')
                );
            }
            if (\SchoolAdministration\School\Contacts::companies($students) !== []) {
                $this->tabs->addTab(
                    ilSchoolAdministrationManageGUI::TAB_COMPANIES,
                    $this->txt('mng_tab_companies'),
                    $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationManageGUI::class, 'companies_show')
                );
            }
        }
        if ($this->access->checkAccess('write', '', $this->object->getRefId()) && $this->mayChangeSettings()) {
            $this->tabs->addTab(
                self::TAB_SETTINGS,
                $this->lng->txt('settings'),
                $this->ctrl->getLinkTarget($this, self::CMD_EDIT_PROPERTIES)
            );
        }
        $this->addPermissionTab();
    }

    /** In a group "Rechte" is the tab of the group: the permissions of the object itself are here, for who may change them. */
    private function settingsSubTabs(): void
    {
        if ($this->frame() === null || !$this->access->checkAccess('edit_permission', '', $this->object->getRefId())) {
            return;
        }
        $this->tabs->addSubTab('properties', $this->lng->txt('settings'), $this->ctrl->getLinkTarget($this, self::CMD_EDIT_PROPERTIES));
        $this->tabs->addSubTab('object_perm', $this->txt('hub_sub_permissions'), $this->ctrl->getLinkTargetByClass(ilPermissionGUI::class, 'perm'));
        $this->tabs->activateSubTab('properties');
    }

    /** In an object of an ILIAS group every teacher of the school may have "write": the settings are for its class teachers and the school management. */
    private function mayChangeSettings(): bool
    {
        return !\SchoolAdministration\School\Staff::isRestricted($this->getModuleObjId())
            || ilSchoolAdministrationManageGUI::mayUse((int) $this->object->getRefId());
    }

    private function mayWrite(): bool
    {
        return $this->access->checkAccess('write', '', $this->object->getRefId());
    }

    // ---------------------------------------------------------------------
    // Content: list of module entries
    // ---------------------------------------------------------------------

    /**
     * Users with "write" see all entries; users with "read" only see the
     * entries relevant for them (frontend).
     *
     * @return list<Entry>
     */
    private function getVisibleEntries(): array
    {
        return \SchoolAdministration\Hub\EntryVisibility::filter(
            $this->entries()->getByObject($this->object->getId()),
            $this->mayWrite(),
            (int) $this->user->getId(),
            $this->plugin
        );
    }

    /** False for entries of a protected module the user may not delete (see ProtectedEntries). */
    private function mayDeleteEntry(Entry $entry): bool
    {
        $module = ModuleRegistry::get($entry->module, $this->plugin);
        // who may not create entries of the module may not delete them either
        if ($module instanceof \SchoolAdministration\Module\CreationGate
            && !$module->mayCreate((int) $this->object->getId(), (int) $this->object->getRefId(), (int) $this->user->getId())) {
            return false;
        }
        return !$module instanceof ProtectedEntries || $module->mayDelete($entry, $this->user->getId());
    }

    /**
     * Modules a new entry can be made of: switched on, creatable, and the
     * module allows the person (e.g. Notenabfrage: class teachers, see CreationGate).
     *
     * @return array<string, string>
     */
    private function creatableModules(): array
    {
        return array_filter(
            ModuleRegistry::getOptions($this->plugin),
            fn(string $id): bool => !($module = ModuleRegistry::get($id, $this->plugin)) instanceof \SchoolAdministration\Module\CreationGate
                || $module->mayCreate((int) $this->object->getId(), (int) $this->object->getRefId(), (int) $this->user->getId()),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** False for entries of a protected module the user may not see (see ProtectedEntries). */
    private function mayAccessEntry(Entry $entry): bool
    {
        $module = ModuleRegistry::get($entry->module, $this->plugin);
        return !$module instanceof ProtectedEntries || $module->mayAccess($entry, $this->user->getId());
    }

    /** Tab "Inhalt": the module entries as cards (see deck()). */
    private function showContent(): void
    {
        $this->tabs->activateTab(self::TAB_CONTENT);
        $write = $this->mayWrite();
        if ($write) {
            $this->toolbar->addComponent($this->ui_factory->button()->primary(
                $this->txt('entry_add'),
                $this->ctrl->getLinkTarget($this, 'addEntry')
            ));
        }

        $intro = '<p>' . $this->e($this->txt($write ? 'hub_info_write' : 'hub_info_read')) . '</p>';
        $entries = $this->getVisibleEntries();
        if ($this->mayOverview()) {
            global $DIC;
            foreach (GuestDays::all($DIC->database(), $this->getModuleObjId()) as $day) {
                $entries[] = $day['entry'];
            }
        }
        if ($entries === []) {
            $this->tpl->setContent($intro . $this->ui_renderer->render(
                $this->ui_factory->messageBox()->info($this->txt($write ? 'hub_empty_write' : 'hub_empty_read'))
            ));
            return;
        }

        $today = date('Y-m-d');
        $upcoming = \SchoolAdministration\Hub\EntryVisibility::upcoming($entries, $today);
        $past = array_values(array_filter($entries, static fn(Entry $e) => $e->eventDate !== null && $e->eventDate < $today));
        usort($past, static fn(Entry $a, Entry $b) => [$b->eventDate, $a->title] <=> [$a->eventDate, $b->title]);
        // trainers (start page after login): exactly one current day opens directly
        if (!$write && count($upcoming) === 1) {
            $this->ctrl->redirectToURL($this->entryLink($upcoming[0], 'showEntry'));
        }

        $html = $intro . ($upcoming === []
            ? $this->ui_renderer->render($this->ui_factory->messageBox()->info($this->txt('hub_no_upcoming')))
            : $this->ui_renderer->render($this->deck($upcoming, $write)));
        if ($past !== []) {
            $accordion = new ilAccordionGUI();
            $accordion->setId('xsa_past_' . $this->object->getId());
            $accordion->setBehaviour(ilAccordionGUI::ALL_CLOSED);
            $accordion->addItem(
                sprintf($this->txt('hub_past'), count($past)),
                $this->ui_renderer->render($this->deck($past, $write))
            );
            $html .= $accordion->getHTML();
        }
        $this->tpl->setContent($html);
    }

    /** @param list<Entry> $entries */
    private function deck(array $entries, bool $write): \ILIAS\UI\Component\Deck\Deck
    {
        $f = $this->ui_factory;
        $cards = [];
        foreach ($entries as $entry) {
            $module = ModuleRegistry::get($entry->module, $this->plugin);
            // a day of another class: only its own page here
            $guest = $entry->objId !== $this->getModuleObjId();
            $open = $guest ? GuestDayPage::link($this, $entry->id) : $this->entryLink($entry, 'showEntry');
            $items = [$this->txt('module') => $this->e($this->txt($module->getTitleLangKey()))];
            if ($module instanceof \SchoolAdministration\Module\CardProperties) {
                // e.g. Absentismus: no date, but the number of running procedures
                foreach ($module->cardProperties($entry) as $label => $value) {
                    $items[$label] = $this->e($value);
                }
            } else {
                $items[$this->txt('entry_date')] = $this->e($entry->eventDate !== null
                    ? ilDatePresentation::formatDate(new ilDate($entry->eventDate, IL_CAL_DATE))
                    : '–');
            }
            if ($guest) {
                $items[$this->txt('tcd_guest_host')] = $this->e(ilObjSchoolAdministration::lookupClassTitle($entry->objId));
            }
            $status = [];
            if (!$entry->online) {
                $status[] = $this->lng->txt('offline');
            }
            if (!ModuleRegistry::isEnabled($entry->module)) {
                $status[] = $this->txt('module_disabled_short');
            }
            if ($status !== []) {
                $items[$this->txt('entry_status')] = '<span class="il_ItemAlertProperty">' . $this->e(implode(', ', $status)) . '</span>';
            }
            $sections = [$f->listing()->descriptive($items)];
            if ($entry->description !== '') {
                $short = mb_strlen($entry->description) > 200 ? mb_substr($entry->description, 0, 200) . '…' : $entry->description;
                $sections[] = $f->legacy('<p>' . nl2br($this->e($short)) . '</p>');
            }
            $sections[] = $f->button()->standard($this->txt('entry_open'), $open);
            if ($write && !$guest) {
                $this->ctrl->setParameter($this, 'entry_id', $entry->id);
                $delete = $this->ctrl->getLinkTarget($this, 'confirmDeleteEntry');
                $this->ctrl->setParameter($this, 'entry_id', null);
                $tabs = $module->getBackendTabs();
                $sections[] = $f->dropdown()->standard(array_merge(
                    [$f->button()->shy($this->txt('entry_manage'), $this->entryLink($entry, match (true) {
                        // a workflow goes on at its first open step
                        $module instanceof \SchoolAdministration\Module\EntryWorkflow => 'showEntry',
                        $tabs !== [] => $tabs[0]->command,
                        default => 'editEntry',
                    }))],
                    $this->mayDeleteEntry($entry) ? [$f->button()->shy($this->lng->txt('delete'), $delete)] : []
                ))->withLabel($this->lng->txt('actions'));
            }
            $cards[] = $f->card()->standard($this->e($entry->title))
                ->withTitleAction($open)
                ->withSections($sections);
        }
        return $f->deck($cards)->withNormalCardsSize();
    }

    private function entryLink(Entry $entry, string $cmd): string
    {
        $this->ctrl->setParameterByClass(ilSchoolAdministrationEntryGUI::class, ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $entry->id);
        $link = $this->ctrl->getLinkTargetByClass(ilSchoolAdministrationEntryGUI::class, $cmd);
        $this->ctrl->setParameterByClass(ilSchoolAdministrationEntryGUI::class, ilSchoolAdministrationEntryGUI::PARAM_ENTRY, null);
        return $link;
    }

    // ---------------------------------------------------------------------
    // Add an entry
    // ---------------------------------------------------------------------

    private function entryForm(): StandardForm
    {
        $field = $this->ui_factory->input()->field();
        $radio = $field->radio($this->txt('module'), $this->txt('entry_module_info'))->withRequired(true);
        $options = $this->creatableModules();
        foreach ($options as $id => $title) {
            $radio = $radio->withOption(
                $id,
                $title,
                $this->txt(ModuleRegistry::get($id, $this->plugin)->getDescriptionLangKey())
            );
        }
        if (count($options) === 1) {
            $radio = $radio->withValue((string) array_key_first($options));
        }
        return $this->ui_factory->input()->container()->form()->standard(
            $this->ctrl->getFormAction($this, 'createEntry'),
            ['entry' => $field->section([
                'module' => $radio,
                'title' => $field->text($this->lng->txt('title'), $this->txt('entry_title_info'))
                    ->withRequired(true)
                    ->withMaxLength(255),
                'description' => $field->textarea($this->lng->txt('description'), $this->txt('entry_description_info')),
            ], $this->txt('entry_add'), $this->txt('entry_add_info'))]
        )->withSubmitLabel($this->txt('entry_add'));
    }

    private function addEntry(): void
    {
        // the Bildungsgang first: every module follows it (user decision 2026-12-27)
        if (\SchoolAdministration\School\Gui\TrackChoice::missing((int) $this->object->getId())) {
            $this->tpl->setContent(
                \SchoolAdministration\School\Gui\TrackChoice::box($this, $this->plugin, (int) $this->object->getId(), (int) $this->object->getRefId(), 'addEntry')
                . $this->ui_renderer->render($this->ui_factory->button()->standard(
                    $this->lng->txt('cancel'),
                    $this->ctrl->getLinkTarget($this, self::CMD_SHOW_CONTENT)
                ))
            );
            return;
        }
        if ($this->creatableModules() === []) {
            $this->tpl->setOnScreenMessage('failure', $this->txt('entry_no_modules'), true);
            $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
        }
        $hints = '';
        foreach (array_keys(ModuleRegistry::getOptions($this->plugin)) as $id) {
            $module = ModuleRegistry::get($id, $this->plugin);
            $hint = $module instanceof \SchoolAdministration\Module\CreationHint
                ? $module->creationHint((int) $this->object->getId(), (int) $this->object->getRefId(), (int) $this->user->getId())
                : '';
            if ($hint !== '') {
                $hints .= $this->ui_renderer->render($this->ui_factory->messageBox()->info($hint));
            }
        }
        $this->tpl->setContent(
            $hints
            . $this->ui_renderer->render($this->entryForm())
            . $this->ui_renderer->render($this->ui_factory->button()->standard(
                $this->lng->txt('cancel'),
                $this->ctrl->getLinkTarget($this, self::CMD_SHOW_CONTENT)
            ))
        );
    }

    private function createEntry(): void
    {
        $form = $this->entryForm()->withRequest($this->request);
        $data = $form->getData();
        $module = (string) ($data['entry']['module'] ?? '');
        if (\SchoolAdministration\School\Gui\TrackChoice::missing((int) $this->object->getId())) {
            $this->ctrl->redirect($this, 'addEntry');
        }
        if (!is_array($data) || !array_key_exists($module, $this->creatableModules())) {
            $this->tpl->setContent($this->ui_renderer->render($form));
            return;
        }
        $entry = $this->entries()->create(
            $this->object->getId(),
            $module,
            trim((string) $data['entry']['title']),
            trim((string) ($data['entry']['description'] ?? ''))
        );
        $this->tpl->setOnScreenMessage('success', $this->txt('entry_added'), true);
        $this->ctrl->setParameterByClass(ilSchoolAdministrationEntryGUI::class, ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $entry->id);
        $instance = ModuleRegistry::get($module, $this->plugin);
        if ($instance instanceof ProtectedEntries) {
            // records the creator
            $instance->entryCreated($entry, $this->user->getId());
        }
        // every new entry starts with its first step
        $tabs = $instance->getBackendTabs();
        $this->ctrl->redirectByClass(ilSchoolAdministrationEntryGUI::class, $tabs !== [] ? $tabs[0]->command : 'editEntry');
    }

    // ---------------------------------------------------------------------
    // Delete an entry
    // ---------------------------------------------------------------------

    private function confirmDeleteEntry(): void
    {
        $entry = $this->requireDeletable();
        $module = ModuleRegistry::get($entry->module, $this->plugin);
        // one row of buttons; "notify by e-mail" only if accounts are deleted
        $confirm = \SchoolAdministration\UI\DeleteForm::build(
            $this->plugin,
            $this->ctrl->getFormAction($this, 'deleteEntry'),
            'deleteEntry',
            self::CMD_SHOW_CONTENT,
            $this->txt('entry_confirm_delete'),
            [['name' => 'entry_id', 'value' => (string) $entry->id, 'label' => $entry->title]],
            $module->notifiesOnDelete($entry)
        );
        // what goes with the entry: group, booking pool, accounts, bookings
        $summary = $module->getDeletionSummary($entry);
        $html = '';
        if ($summary !== []) {
            global $DIC;
            $ui = $DIC->ui();
            $html = $ui->renderer()->render($ui->factory()->messageBox()->confirmation($this->txt('del_summary_info')))
                . $ui->renderer()->render($ui->factory()->listing()->unordered(array_map(
                    static fn(string $line) => htmlspecialchars($line, ENT_QUOTES, 'UTF-8'),
                    $summary
                )));
        }
        $this->tpl->setContent($html . $confirm->getHTML());
    }

    private function deleteEntry(): void
    {
        $entry = $this->requireDeletable();
        $notify = \SchoolAdministration\UI\DeleteForm::notifyRequested();
        (new EntryService($this->plugin, $this->entries()))->delete($entry, $notify);
        $this->tpl->setOnScreenMessage('success', $this->txt($notify ? 'entry_deleted' : 'entry_deleted_no_mail'), true);
        $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
    }

    private function requireDeletable(): Entry
    {
        $entry = $this->requireEntry();
        if (!$this->mayDeleteEntry($entry)) {
            $this->tpl->setOnScreenMessage('failure', $this->txt('entry_no_delete'), true);
            $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
        }
        return $entry;
    }

    /** Entry from a row action, the confirmation form or "entry_id". */
    private function requireEntry(): Entry
    {
        global $DIC;
        $wrapper = $DIC->http()->wrapper();
        $int = $this->refinery->kindlyTo()->int();
        $id = ListTable::getRequestedId(ilSchoolAdministrationEntryGUI::NS_ENTRIES);
        if ($id === 0 && $wrapper->query()->has('entry_id')) {
            $id = $wrapper->query()->retrieve('entry_id', $int);
        }
        if ($id === 0 && $wrapper->post()->has('entry_id')) {
            $id = $wrapper->post()->retrieve('entry_id', $this->refinery->byTrying([
                $int,
                $this->refinery->custom()->transformation(static fn($v) => (int) (is_array($v) ? reset($v) : $v)),
            ]));
        }
        $entry = $this->entries()->get($id, $this->object->getId());
        if ($entry === null || !$this->mayAccessEntry($entry)) {
            $this->tpl->setOnScreenMessage('failure', $this->txt('entry_not_found'), true);
            $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
        }
        return $entry;
    }

    // ---------------------------------------------------------------------
    // Creation: title, description and the class (one object = one class)
    // ---------------------------------------------------------------------

    protected function initCreateForm(string $new_type): \ILIAS\UI\Component\Input\Container\Form\Standard|ilPropertyFormGUI|array
    {
        $fields['title_and_description'] = (new ilObject())->getObjectProperties()->getPropertyTitleAndDescription()->toForm(
            $this->lng,
            $this->ui_factory->input()->field(),
            $this->refinery
        );
        $fields['school_class'] = $this->ui_factory->input()->field()
            ->text($this->txt('hub_class'), $this->txt('hub_class_info'))
            ->withMaxLength(100);
        $tracks = $this->tracks();
        if ($tracks !== []) {
            $fields['school_form'] = $this->ui_factory->input()->field()
                ->select($this->txt('hub_track'), $tracks, $this->txt('hub_track_info'))
                ->withRequired(true)
                ->withValue(count($tracks) === 1 ? (string) array_key_first($tracks) : null);
        }
        $didactic = $this->didacticTemplatesToForm();
        if ($didactic !== null) {
            $fields['didactic_templates'] = $didactic;
        }
        return $this->ui_factory->input()->container()->form()->standard($this->ctrl->getFormAction($this, 'save'), $fields)
            ->withSubmitLabel(ilObjectPlugin::lookupTxtById(ilSchoolAdministrationPlugin::ID, ilSchoolAdministrationPlugin::ID . '_add'));
    }

    /** @return array<string, string> education programmes of the administration: id => title */
    private function tracks(): array
    {
        global $DIC;
        $tracks = [];
        foreach ((new \SchoolAdministration\Modules\Absent\Data\SchoolFormRepository($DIC->database()))->all() as $id => $title) {
            $tracks[(string) $id] = $title;
        }
        return $tracks;
    }

    protected function afterSave(ilObject $new_object): void
    {
        $data = $this->initCreateForm(ilSchoolAdministrationPlugin::ID)->withRequest($this->request)->getData();
        if ($new_object instanceof ilObjSchoolAdministration && is_array($data)) {
            $new_object->setClassTitle((string) ($data['school_class'] ?? ''));
            $new_object->setSchoolFormId((int) ($data['school_form'] ?? 0));
            $new_object->update();
        }
        parent::afterSave($new_object);
    }

    // ---------------------------------------------------------------------
    // Settings of the hub: title, description, online
    // ---------------------------------------------------------------------

    private function initPropertiesForm(): ilPropertyFormGUI
    {
        /** @var ilObjSchoolAdministration $obj */
        $obj = $this->object;

        $form = new ilPropertyFormGUI();
        $form->setTitle($this->lng->txt('settings'));
        $form->setDescription($this->txt('hub_settings_info'));
        $form->setFormAction($this->ctrl->getFormAction($this, self::CMD_SAVE_PROPERTIES));

        $title = new ilTextInputGUI($this->lng->txt('title'), 'title');
        $title->setInfo($this->txt('title_info'));
        $title->setRequired(true);
        $title->setValue($obj->getTitle());
        $form->addItem($title);

        $desc = new ilTextAreaInputGUI($this->lng->txt('description'), 'desc');
        $desc->setInfo($this->txt('description_info'));
        $desc->setValue($obj->getDescription());
        $form->addItem($desc);

        $class = new ilTextInputGUI($this->txt('hub_class'), 'class_title');
        $class->setInfo($this->txt('hub_class_info'));
        $class->setMaxLength(100);
        $class->setValue($obj->getClassTitle());
        $form->addItem($class);

        $tracks = $this->tracks();
        if ($tracks !== []) {
            $track = new ilSelectInputGUI($this->txt('hub_track'), 'school_form');
            $current = (string) $obj->getSchoolFormId();
            $track->setOptions(isset($tracks[$current]) ? $tracks : ['' => $this->lng->txt('please_select')] + $tracks);
            $track->setValue($current);
            $track->setInfo($this->txt('hub_track_info'));
            $track->setRequired(true);
            $form->addItem($track);
        }

        $online = new ilCheckboxInputGUI($this->txt('online'), 'online');
        $online->setInfo($this->txt('online_info'));
        $online->setChecked($obj->isOnline());
        $form->addItem($online);

        $form->addCommandButton(self::CMD_SAVE_PROPERTIES, $this->lng->txt('save'));
        return $form;
    }

    private function editProperties(): void
    {
        $this->tpl->setContent($this->initPropertiesForm()->getHTML() . $this->groupForm() . $this->demoForm());
    }

    // ---------------------------------------------------------------------
    // The ILIAS group or course of the object (user decision 2026-12-26)
    // ---------------------------------------------------------------------

    /** Below the settings: the group. The object belongs to it for good, only the administration corrects it. */
    private function groupForm(): string
    {
        $group = \SchoolAdministration\School\Staff::groupOf($this->getModuleObjId());
        if ($group === 0) {
            return '';
        }
        $form = new ilPropertyFormGUI();
        $form->setTitle($this->txt('grp_settings_title'));
        $form->setFormAction($this->ctrl->getFormAction($this));
        $form->setDescription(\SchoolAdministration\Hub\GroupStaff::isGroup($group)
            ? sprintf($this->txt('grp_settings_info'), $this->e(ilObject::_lookupTitle(ilObject::_lookupObjId($group))))
            : $this->txt('grp_settings_gone'));
        return $form->getHTML();
    }

    // ---------------------------------------------------------------------
    // Demo data (user decision 2026-12-18): only in an empty object
    // ---------------------------------------------------------------------

    private function demo(): \SchoolAdministration\Demo\DemoContent
    {
        global $DIC;
        return new \SchoolAdministration\Demo\DemoContent($DIC->database(), $this->plugin);
    }

    /** Below the settings: fill an empty object, or delete the demo data again. */
    private function demoForm(): string
    {
        if (!ilSchoolAdministrationManageGUI::mayUse((int) $this->object->getRefId())) {
            return '';
        }
        $objId = (int) $this->object->getId();
        $form = new ilPropertyFormGUI();
        $form->setTitle($this->txt('demo_title'));
        $form->setFormAction($this->ctrl->getFormAction($this));
        if (\SchoolAdministration\Demo\Demo::isDemo($objId)) {
            $form->setDescription($this->txt('demo_active'));
            $form->addCommandButton('confirmClearDemo', $this->txt('demo_clear'));
        } elseif ($this->demo()->isEmpty($objId)) {
            $form->setDescription($this->txt('demo_info'));
            $form->addCommandButton('fillDemo', $this->txt('demo_fill'));
        } else {
            $form->setDescription($this->txt('demo_not_empty'));
        }
        return $form->getHTML();
    }

    private function fillDemo(): void
    {
        /** @var ilObjSchoolAdministration $obj */
        $obj = $this->object;
        if ($this->request->getMethod() !== 'POST' || !$this->demo()->isEmpty((int) $obj->getId())
            || \SchoolAdministration\Demo\Demo::isDemo((int) $obj->getId())) {
            $this->ctrl->redirect($this, self::CMD_EDIT_PROPERTIES);
        }
        $this->demo()->fill($obj, (int) $this->user->getId());
        $this->tpl->setOnScreenMessage('success', $this->txt('demo_filled'), true);
        $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
    }

    private function confirmClearDemo(): void
    {
        if (!\SchoolAdministration\Demo\Demo::isDemo((int) $this->object->getId())) {
            $this->ctrl->redirect($this, self::CMD_EDIT_PROPERTIES);
        }
        $confirm = new ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this));
        $confirm->setHeaderText($this->txt('demo_clear_confirm'));
        $confirm->setConfirm($this->txt('demo_clear'), 'clearDemo');
        $confirm->setCancel($this->lng->txt('cancel'), self::CMD_EDIT_PROPERTIES);
        $this->tpl->setContent($confirm->getHTML());
    }

    private function clearDemo(): void
    {
        /** @var ilObjSchoolAdministration $obj */
        $obj = $this->object;
        if ($this->request->getMethod() === 'POST' && \SchoolAdministration\Demo\Demo::isDemo((int) $obj->getId())) {
            $this->demo()->clear($obj);
            $this->tpl->setOnScreenMessage('success', $this->txt('demo_cleared'), true);
        }
        $this->ctrl->redirect($this, self::CMD_EDIT_PROPERTIES);
    }

    private function saveProperties(): void
    {
        /** @var ilObjSchoolAdministration $obj */
        $obj = $this->object;
        $form = $this->initPropertiesForm();

        if ($form->checkInput()) {
            $obj->setTitle((string) $form->getInput('title'));
            $obj->setDescription((string) $form->getInput('desc'));
            $obj->setOnline((bool) $form->getInput('online'));
            $obj->setClassTitle((string) $form->getInput('class_title'));
            if ($this->tracks() !== []) {
                $obj->setSchoolFormId((int) $form->getInput('school_form'));
            }
            $obj->update();
            $this->tpl->setOnScreenMessage('success', $this->lng->txt('msg_obj_modified'), true);
            $this->ctrl->redirect($this, self::CMD_EDIT_PROPERTIES);
        }

        $form->setValuesByPost();
        $this->tpl->setContent($form->getHTML());
    }

    /** Info tab: number of entries of the hub. */
    public function addInfoItems(ilInfoScreenGUI $info): void
    {
        $info->addSection($this->txt('hub_entries'));
        $info->addProperty($this->txt('hub_entry_count'), (string) count($this->getVisibleEntries()));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function entries(): EntryRepository
    {
        global $DIC;
        return new EntryRepository($DIC->database());
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function getModuleRefId(): int
    {
        return (int) $this->object->getRefId();
    }

    public function getModuleObjId(): int
    {
        return (int) $this->object->getId();
    }

    public function getSchoolObject(): ilObjSchoolAdministration
    {
        /** @var ilObjSchoolAdministration $obj */
        $obj = $this->object;
        return $obj;
    }

    public function getPluginObject(): ilSchoolAdministrationPlugin
    {
        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $this->plugin;
        return $plugin;
    }
}
