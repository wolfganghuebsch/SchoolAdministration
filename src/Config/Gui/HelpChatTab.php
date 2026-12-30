<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\HelpChat\AiState;
use SchoolAdministration\HelpChat\HelpChat;
use SchoolAdministration\HelpChat\Manual;
use SchoolAdministration\UI\Html;

/**
 * General › Hilfe-Chat (user messages 2026-12-29): off by default, and only
 * to be switched on together with the confirmation that the school has a
 * contract for data processing with the AI service. The same switch shares the
 * AI connection of the plugin LearningPageAssistant, and on top stands whether
 * the chat runs or what is missing.
 */
final class HelpChatTab extends ConfigTab
{
    /** Post variable of the tree picker of the additional learning modules. */
    public const POSTVAR = 'xsa_hc_ref';
    private const MANUALS = 'manuals';
    private const CONTRACT = 'contract';
    private const ON = 'chat_on';
    private const STUDENTS = 'students';
    private const TASK = 'task';
    private const MAX_TASK = 3000;

    /**
     * The tree to tick further learning modules in. It begins empty: ILIAS only
     * takes over ticks in opened branches, so chosen ones could get lost there.
     */
    public static function picker(\ilPlugin $plugin, \ilPropertyFormGUI $form): \ilRepositorySelector2InputGUI
    {
        $input = new \ilRepositorySelector2InputGUI($plugin->txt('hc_cfg_manual_add'), self::POSTVAR, true, $form);
        $input->setInfo($plugin->txt('hc_cfg_manual_info'));
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', 'fold', 'lm']);
        $explorer->setSelectableTypes(['lm']);
        return $input;
    }

    public function getId(): string
    {
        return 'helpchat';
    }

    public function execute(string $action): string
    {
        $form = $action === 'save' ? $this->save() : $this->buildForm()->getHTML();
        return $this->state() . $form;
    }

    /** Whether the chat runs, else everything that is missing, with the way to the AI connection. */
    private function state(): string
    {
        $ai = AiState::read();
        $settings = new Settings();
        $missing = $ai->missing($settings->getBool(HelpChat::SETTING_CONTRACT), HelpChat::isOn());
        if ($missing === []) {
            return $this->render($this->ui->messageBox()->success($this->txt('hc_cfg_running')));
        }
        $parts = array_map(fn(string $key): string => $this->txt('hc_cfg_miss_' . $key), $missing);
        $box = $this->ui->messageBox()->info(sprintf($this->txt('hc_cfg_not_running'), implode(', ', $parts)));
        $place = match (true) {
            in_array(AiState::CONNECTION, $missing, true) => ['hc_cfg_connection_open', 'connection'],
            array_intersect([AiState::APPROVAL, AiState::UPDATE_OR_APPROVAL], $missing) !== [] => ['hc_cfg_approval_open', 'connection'],
            in_array(AiState::RELEASE, $missing, true) => ['hc_cfg_release_open', 'general'],
            default => null,
        };
        $url = $place !== null ? ConfigLink::toLearningPages($place[1]) : null;
        if ($url !== null) {
            $box = $box->withButtons([$this->ui->button()->standard($this->txt($place[0]), $url)]);
        }
        return $this->render($box);
    }

    private function buildForm(): \ilPropertyFormGUI
    {
        $settings = new Settings();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setTitle($this->txt('cfg_tab_helpchat'));

        $contract = new \ilCheckboxInputGUI($this->txt('hc_cfg_contract'), self::CONTRACT);
        $contract->setInfo($this->txt('hc_cfg_contract_info'));
        $contract->setChecked($settings->getBool(HelpChat::SETTING_CONTRACT));
        $form->addItem($contract);

        $on = new \ilCheckboxInputGUI($this->txt('hc_cfg_on'), self::ON);
        $ai = AiState::read();
        $on->setInfo($this->txt($ai->known ? 'hc_cfg_on_share_info' : 'hc_cfg_on_info'));
        $on->setChecked($ai->shownOn(HelpChat::isOn()));
        $form->addItem($on);

        $students = new \ilCheckboxInputGUI($this->txt('hc_cfg_students'), self::STUDENTS);
        $students->setInfo($this->txt('hc_cfg_students_info'));
        $students->setChecked($settings->getBool(HelpChat::SETTING_STUDENTS));
        $form->addItem($students);

        $form->addItem($this->iliasHelp());
        $chosen = HelpChat::chosenManuals();
        $gone = count($chosen) < count(HelpChat::manualRefs());
        if ($chosen !== []) {
            $manuals = new \ilCheckboxGroupInputGUI($this->txt('hc_cfg_manual'), self::MANUALS);
            $manuals->setInfo($this->txt($gone ? 'hc_cfg_manual_gone' : 'hc_cfg_manual_drop'));
            foreach ($chosen as $refId => $manual) {
                $manuals->addOption(new \ilCheckboxOption(Html::e($manual->title()), (string) $refId));
            }
            $manuals->setValue(array_map('strval', array_keys($chosen)));
            $form->addItem($manuals);
        }
        $form->addItem(self::picker($this->plugin, $form));

        $task = new \ilTextAreaInputGUI($this->txt('hc_cfg_task'), self::TASK);
        $task->setInfo($this->txt('hc_cfg_task_info'));
        $task->setRows(8);
        $task->setMaxNumOfChars(self::MAX_TASK);
        $task->setValue(HelpChat::task($this->plugin));
        $form->addItem($task);

        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    /** Nothing to choose: the packages switched on in ILIAS are used. Without one a link to the place. */
    private function iliasHelp(): \ilCustomInputGUI
    {
        $titles = array_map(static fn(Manual $m): string => $m->title(), HelpChat::iliasHelp());
        $input = new \ilCustomInputGUI($this->txt('hc_cfg_ilias'), 'ilias_help');
        $input->setInfo($this->txt($titles !== [] ? 'hc_cfg_ilias_info' : 'hc_cfg_ilias_none_info'));
        $input->setHtml($titles !== []
            ? htmlspecialchars(implode(', ', $titles), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : $this->render($this->ui->link()->standard($this->txt('hc_cfg_ilias_open'), $this->iliasHelpSettings())));
        return $input;
    }

    private function iliasHelpSettings(): string
    {
        $settings = array_values(\ilObject::_getObjectsByType('hlps'))[0] ?? null;
        $refId = $settings !== null ? (int) (array_values(\ilObject::_getAllReferences((int) $settings['obj_id']))[0] ?? 0) : 0;
        $this->ctrl->setParameterByClass(\ilObjHelpSettingsGUI::class, 'ref_id', $refId);
        $link = $this->ctrl->getLinkTargetByClass([\ilAdministrationGUI::class, \ilObjHelpSettingsGUI::class], 'view');
        $this->ctrl->clearParameterByClass(\ilObjHelpSettingsGUI::class, 'ref_id');
        return $link;
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $valid = $form->checkInput();
        $on = (bool) $form->getInput(self::ON);
        $contract = (bool) $form->getInput(self::CONTRACT);
        if ($on && !$contract) {
            $this->failure($this->txt('hc_cfg_contract_needed'));
            $valid = false;
        }
        if (!$valid) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $ai = AiState::read();
        if ($on && !$ai->share(true)) {
            $this->failure($this->txt('hc_cfg_share_failed'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        // the chat goes off in any case; the connection only for the role Administrator
        $stillShared = !$on && HelpChat::isOn() && !$ai->share(false);
        $settings = new Settings();
        $settings->setBool(HelpChat::SETTING_CONTRACT, $contract);
        $settings->setBool(HelpChat::SETTING_ON, $on);
        $settings->setBool(HelpChat::SETTING_STUDENTS, (bool) $form->getInput(self::STUDENTS));
        $kept = HelpChat::chosenManuals() !== [] ? (array) $form->getInput(self::MANUALS) : [];
        $picked = array_map('intval', [...$kept, ...(array) $form->getInput(self::POSTVAR)]);
        HelpChat::chooseManuals(array_values(array_filter($picked, static fn(int $id): bool => $id > 0 && \ilObject::_lookupType($id, true) === 'lm')));
        // the default itself is not stored: it follows the language file
        $task = trim((string) $form->getInput(self::TASK));
        $settings->set(HelpChat::SETTING_TASK, $task === trim($this->txt('hc_task')) ? '' : $task);
        $this->success($stillShared ? 'hc_cfg_still_shared' : 'cfg_saved');
        $this->redirect('show');
    }
}
