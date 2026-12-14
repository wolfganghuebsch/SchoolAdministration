<?php

declare(strict_types=1);

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\UI\ListTable;

/**
 * The School Administration object is a hub (usually one per school or
 * department). Its content is a list of module entries; each entry is
 * opened in ilSchoolAdministrationEntryGUI.
 *
 * @ilCtrl_isCalledBy ilObjSchoolAdministrationGUI: ilRepositoryGUI, ilAdministrationGUI, ilObjPluginDispatchGUI
 * @ilCtrl_Calls ilObjSchoolAdministrationGUI: ilPermissionGUI, ilInfoScreenGUI, ilObjectCopyGUI, ilCommonActionDispatcherGUI, ilSchoolAdministrationEntryGUI
 */
class ilObjSchoolAdministrationGUI extends ilObjectPluginGUI
{
    private const CMD_SHOW_CONTENT = 'showContent';
    private const CMD_EDIT_PROPERTIES = 'editProperties';
    private const CMD_SAVE_PROPERTIES = 'saveProperties';
    private const TAB_CONTENT = 'content';
    private const TAB_SETTINGS = 'settings';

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
        return self::CMD_SHOW_CONTENT;
    }

    public function performCommand(string $cmd): void
    {
        $this->setTitleAndDescription();

        if (strtolower((string) $this->ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationEntryGUI::class)) {
            $this->checkPermission('read');
            $this->ctrl->forwardCommand(new ilSchoolAdministrationEntryGUI($this));
            return;
        }

        switch ($cmd) {
            case self::CMD_EDIT_PROPERTIES:
            case self::CMD_SAVE_PROPERTIES:
                $this->checkPermission('write');
                $this->tabs->activateTab(self::TAB_SETTINGS);
                $this->$cmd();
                break;
            case 'addEntry':
            case 'createEntry':
            case 'confirmDeleteEntry':
            case 'deleteEntry':
                $this->checkPermission('write');
                $this->tabs->activateTab(self::TAB_CONTENT);
                $this->$cmd();
                break;
            case self::CMD_SHOW_CONTENT:
            default:
                $this->checkPermission('read');
                $this->showContent();
                break;
        }
    }

    /** Tab order like core objects: Content, Info, Settings, Permissions. */
    protected function setTabs(): void
    {
        if ($this->access->checkAccess('read', '', $this->object->getRefId())) {
            $this->tabs->addTab(
                self::TAB_CONTENT,
                $this->txt('content'),
                $this->ctrl->getLinkTarget($this, self::CMD_SHOW_CONTENT)
            );
        }
        $this->addInfoTab();
        if ($this->access->checkAccess('write', '', $this->object->getRefId())) {
            $this->tabs->addTab(
                self::TAB_SETTINGS,
                $this->lng->txt('settings'),
                $this->ctrl->getLinkTarget($this, self::CMD_EDIT_PROPERTIES)
            );
        }
        $this->addPermissionTab();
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
        $entries = $this->entries()->getByObject($this->object->getId());
        if ($this->mayWrite()) {
            return $entries;
        }
        $userId = $this->user->getId();
        return array_values(array_filter($entries, function (Entry $e) use ($userId): bool {
            $module = ModuleRegistry::get($e->module, $this->plugin);
            return $e->online && ModuleRegistry::isEnabled($e->module) && $module->isRelevantFor($e, $userId);
        }));
    }

    /**
     * Deck of cards like the ILIAS dashboard: upcoming entries, past ones
     * in a closed accordion "Past dates". "Write" adds the toolbar button
     * "Add module" and an action menu per card.
     */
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
        if ($entries === []) {
            $this->tpl->setContent($intro . $this->ui_renderer->render(
                $this->ui_factory->messageBox()->info($this->txt($write ? 'hub_empty_write' : 'hub_empty_read'))
            ));
            return;
        }

        $today = date('Y-m-d');
        $upcoming = array_values(array_filter($entries, static fn(Entry $e) => $e->eventDate === null || $e->eventDate >= $today));
        $past = array_values(array_filter($entries, static fn(Entry $e) => $e->eventDate !== null && $e->eventDate < $today));
        usort($upcoming, static fn(Entry $a, Entry $b) => [$a->eventDate === null, $a->eventDate, $a->title] <=> [$b->eventDate === null, $b->eventDate, $b->title]);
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
            $open = $this->entryLink($entry, 'showEntry');
            $items = [
                $this->txt('module') => $this->e($this->txt($module->getTitleLangKey())),
                $this->txt('entry_date') => $this->e($entry->eventDate !== null
                    ? ilDatePresentation::formatDate(new ilDate($entry->eventDate, IL_CAL_DATE))
                    : '–'),
            ];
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
            if ($write) {
                $this->ctrl->setParameter($this, 'entry_id', $entry->id);
                $delete = $this->ctrl->getLinkTarget($this, 'confirmDeleteEntry');
                $this->ctrl->setParameter($this, 'entry_id', null);
                $tabs = $module->getBackendTabs();
                $sections[] = $f->dropdown()->standard([
                    $f->button()->shy($this->txt('entry_manage'), $this->entryLink($entry, $tabs !== [] ? $tabs[0]->command : 'editEntry')),
                    $f->button()->shy($this->lng->txt('delete'), $delete),
                ])->withLabel($this->lng->txt('actions'));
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
        $options = ModuleRegistry::getOptions($this->plugin);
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
        if (ModuleRegistry::getOptions($this->plugin) === []) {
            $this->tpl->setOnScreenMessage('failure', $this->txt('entry_no_modules'), true);
            $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
        }
        $this->tpl->setContent(
            $this->ui_renderer->render($this->entryForm())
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
        if (!is_array($data) || !array_key_exists($module, ModuleRegistry::getOptions($this->plugin))) {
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
        $this->ctrl->redirectByClass(ilSchoolAdministrationEntryGUI::class, 'editEntry');
    }

    // ---------------------------------------------------------------------
    // Delete an entry
    // ---------------------------------------------------------------------

    private function confirmDeleteEntry(): void
    {
        $entry = $this->requireEntry();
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
        $entry = $this->requireEntry();
        $notify = \SchoolAdministration\UI\DeleteForm::notifyRequested();
        (new EntryService($this->plugin, $this->entries()))->delete($entry, $notify);
        $this->tpl->setOnScreenMessage('success', $this->txt($notify ? 'entry_deleted' : 'entry_deleted_no_mail'), true);
        $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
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
        if ($entry === null) {
            $this->tpl->setOnScreenMessage('failure', $this->txt('entry_not_found'), true);
            $this->ctrl->redirect($this, self::CMD_SHOW_CONTENT);
        }
        return $entry;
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

        $online = new ilCheckboxInputGUI($this->txt('online'), 'online');
        $online->setInfo($this->txt('online_info'));
        $online->setChecked($obj->isOnline());
        $form->addItem($online);

        $form->addCommandButton(self::CMD_SAVE_PROPERTIES, $this->lng->txt('save'));
        return $form;
    }

    private function editProperties(): void
    {
        $this->tpl->setContent($this->initPropertiesForm()->getHTML());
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
