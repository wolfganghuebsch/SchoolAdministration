<?php

declare(strict_types=1);

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Hub\ClassGroups\ClassGroupsGui;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\LettersGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SettingsGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\SourcesGui;
use SchoolAdministration\UI\ListTable;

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
class ilSchoolAdministrationEntryGUI
{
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

    public function executeCommand(): void
    {
        $entry = $this->resolveEntry();
        if ($entry === null) {
            $this->tpl()->setOnScreenMessage('failure', $this->txt('entry_not_found'), true);
            $this->ctrl->redirect($this->hub, 'showContent');
        }
        $this->entry = $entry;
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
        $module = $this->getModule();
        // the mouse wheel over a form field scrolls the page and never changes a value
        $this->tpl()->addJavaScript($this->getPlugin()->getDirectory() . '/js/wheel.js');

        $this->tabs->clearTargets();
        $this->tpl()->setTitle($entry->title);
        $this->tpl()->setDescription($this->txt($module->getTitleLangKey()) . ($entry->description !== '' ? ' – ' . $entry->description : ''));

        if (!ModuleRegistry::isEnabled($module->getId())) {
            $this->tpl()->setContent($this->render($this->ui()->messageBox()->info($this->txt('module_disabled'))));
            return;
        }

        // async requests of the repository tree pickers (home category, data files, class groups)
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            $this->requireWrite();
            $query = $this->dic->http()->wrapper()->query();
            $postvar = $query->has('postvar') ? $query->retrieve('postvar', $this->dic->refinery()->kindlyTo()->string()) : '';
            $this->ctrl->forwardCommand(match ($postvar) {
                BookingSetupGui::CAT_POSTVAR => (new BookingSetupGui($this, $this->getPlugin()))->buildForm(),
                SourcesGui::FILE_POSTVAR => (new SourcesGui($this, $this->getPlugin()))->fileForm(),
                LettersGui::FILE_POSTVAR => (new LettersGui($this, $this->getPlugin()))->fileForm(),
                default => (new ClassGroupsGui($this))->buildForm(),
            });
            return;
        }

        // user autocomplete of the team form (like ilPermissionGUI > owner)
        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilRepositorySearchGUI::class)) {
            $this->requireWrite();
            $this->ctrl->forwardCommand(new ilRepositorySearchGUI());
            return;
        }

        $cmd = (string) $this->ctrl->getCmd('showEntry');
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
            $this->ctrl->redirect($this, 'showEntry');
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
                $tabs = $module->getBackendTabs();
                $this->dic->toolbar()->addComponent($this->ui()->button()->primary(
                    $this->txt('entry_manage'),
                    $this->ctrl->getLinkTarget($this, $tabs !== [] ? $tabs[0]->command : 'editEntry')
                ));
                $this->dic->toolbar()->addComponent($this->ui()->button()->standard(
                    $this->txt('preview_start'),
                    $this->ctrl->getLinkTarget($this, 'startPreview')
                ));
            }
            $this->tpl()->setContent($module->renderView($this));
            return;
        }

        // management: write only
        $this->requireWrite();
        $this->tabs->setBackTarget($this->txt('entry_back_to_view'), $this->ctrl->getLinkTarget($this, 'showEntry'));
        $this->addTabs($module);
        switch ($cmd) {
            case 'editEntry':
            case 'saveEntry':
                if ($this->moduleHasSettings($module)) {
                    $this->activateModuleTab($module, $cmd);
                } else {
                    $this->tabs->activateTab(self::TAB_SETTINGS);
                }
                $this->tpl()->setContent($cmd === 'saveEntry' ? $this->saveEntry() : $this->render($this->entryForm()));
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
        foreach ($module->getBackendTabs() as $tab) {
            $this->tabs->addTab($tab->id, $this->txt($tab->langKey), $this->ctrl->getLinkTarget($this, $tab->command));
        }
        if (!$this->moduleHasSettings($module)) {
            $this->tabs->addTab(self::TAB_SETTINGS, $this->dic->language()->txt('settings'), $this->ctrl->getLinkTarget($this, 'editEntry'));
        }
    }

    /** The module shows the entry settings as one of its sub tabs (e.g. "Advanced › Settings"). */
    private function moduleHasSettings(ModuleInterface $module): bool
    {
        foreach ($module->getBackendTabs() as $tab) {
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
        foreach ($module->getBackendTabs() as $tab) {
            // a step with a single page shows no sub tab bar
            if ($tab->id !== $tabId || count($tab->subTabs) < 2) {
                continue;
            }
            foreach ($tab->subTabs as $subTab) {
                $this->tabs->addSubTab($subTab->id, $this->txt($subTab->langKey), $this->ctrl->getLinkTarget($this, $subTab->command));
            }
            $this->tabs->activateSubTab((string) $module->getActiveSubTabId($cmd));
        }
    }

    // ---------------------------------------------------------------------
    // Tab "Settings": title and description of the entry (the date is in
    // the module's tabs, e.g. "Consultation day > Date")
    // ---------------------------------------------------------------------

    private function entryForm(): StandardForm
    {
        $field = $this->ui()->input()->field();
        $inputs = [
            'title' => $field->text($this->dic->language()->txt('title'), $this->txt('entry_title_info'))
                ->withRequired(true)
                ->withMaxLength(255)
                ->withValue($this->entry->title),
            'description' => $field->textarea($this->dic->language()->txt('description'), $this->txt('entry_description_info'))
                ->withValue($this->entry->description),
            'online' => $field->checkbox($this->dic->language()->txt('online'), $this->txt('entry_online_info'))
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
            return $this->render($form);
        }
        $general = $data['general'];
        $this->entry->title = trim((string) $general['title']);
        $this->entry->description = trim((string) ($general['description'] ?? ''));
        $this->entry->online = (bool) ($general['online'] ?? false);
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
