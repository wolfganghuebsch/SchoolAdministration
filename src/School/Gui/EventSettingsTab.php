<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Events\EventCalendar;
use SchoolAdministration\Events\EventRepository;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * Termine › Einstellungen (user decision 2026-12-18), only for the class
 * teachers and the school management: the ILIAS groups/courses linked with
 * the object (their calendars are offered for the appointments, their
 * members get the reminder mail) and the preset of the reminder. Offered
 * are the own groups/courses in which this person may add appointments.
 */
final class EventSettingsTab extends ConfigTab
{
    /** Post variable of the tree picker "Gruppe oder Kurs hinzufügen". */
    public const POSTVAR = 'xsa_ev_ref';

    /** Repository tree picker for one group or course (as in core; its async requests come back as ilPropertyFormGUI). */
    public static function picker(\ilPlugin $plugin, \ilPropertyFormGUI $form, string $label = '', string $info = ''): \ilRepositorySelector2InputGUI
    {
        $input = new \ilRepositorySelector2InputGUI($label !== '' ? $label : $plugin->txt('ev_group_add'), self::POSTVAR, false, $form);
        $input->setInfo($info !== '' ? $info : $plugin->txt('ev_group_add_info'));
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', 'fold']);
        $explorer->setSelectableTypes(['crs', 'grp']);
        return $input;
    }

    public function getId(): string
    {
        return 'evset';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        if (!EventsTab::mayManage($this->gui->getSchoolRefId(), $this->gui->getSchoolObjId(), $this->userId())) {
            $this->failure($this->lng('permission_denied'), true);
            $this->ctrl->redirect($this->gui, 'events_show');
        }
        return match ($action) {
            'save' => $this->save(),
            default => Intro::html($this->plugin, 'ev_set_info') . $this->settingsForm()->getHTML(),
        };
    }

    private function repo(): EventRepository
    {
        return new EventRepository($this->dic->database());
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    /** @return array<int, bool> ref id => may be chosen (own groups/courses with "edit_event", and those linked before) */
    private function offered(): array
    {
        $refs = [];
        foreach (\ilParticipants::_getMembershipByType($this->userId(), ['crs', 'grp']) as $objId) {
            foreach (\ilObject::_getAllReferences((int) $objId) as $refId) {
                if (EventCalendar::mayWriteGroup($this->userId(), (int) $refId)) {
                    $refs[(int) $refId] = true;
                }
            }
        }
        foreach ($this->repo()->groups($this->gui->getSchoolObjId()) as $refId) {
            $refs[$refId] = true;
        }
        return $refs;
    }

    private function settingsForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setTitle($this->txt('mng_sub_evset'));

        $titles = [];
        foreach (array_keys($this->offered()) as $refId) {
            $title = \ilObject::_exists($refId, true) && !\ilObject::_isInTrash($refId)
                ? (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) . ' (' . $this->lng('obj_' . \ilObject::_lookupType($refId, true)) . ')'
                : $this->txt('ev_group_gone');
            $titles[$refId] = $title;
        }
        asort($titles);
        $groups = new \ilCheckboxGroupInputGUI($this->txt('ev_groups'), 'groups');
        $own = $this->repo()->ownGroup($this->gui->getSchoolObjId());
        foreach ($titles as $refId => $title) {
            // the own group always belongs to it
            $option = new \ilCheckboxOption($refId === $own ? sprintf($this->txt('ev_group_own'), Html::e($title)) : Html::e($title), (string) $refId);
            $option->setDisabled($refId === $own);
            $groups->addOption($option);
        }
        $groups->setValue(array_map('strval', $this->repo()->groups($this->gui->getSchoolObjId())));
        $groups->setInfo($this->txt($titles === [] ? 'ev_groups_none' : 'ev_groups_info'));
        $form->addItem($groups);
        $form->addItem(self::picker($this->plugin, $form));

        $days = new \ilNumberInputGUI($this->txt('ev_remind_preset'), 'remind_preset');
        $days->setMinValue(0);
        $days->setMaxValue(60);
        $days->setSize(3);
        $days->setSuffix($this->txt('poll_days_before'));
        $days->setInfo($this->txt('ev_remind_preset_info'));
        $days->setValue((string) $this->repo()->remindPreset($this->gui->getSchoolObjId()));
        $form->addItem($days);

        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    private function save(): string
    {
        $form = $this->settingsForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $raw = $form->getInput('groups');
        $offered = $this->offered();
        $refIds = array_values(array_filter(array_map('intval', is_array($raw) ? $raw : []), static fn(int $r): bool => isset($offered[$r])));
        // a group or course picked in the tree: only with the right to add appointments there
        $picked = $form->getInput(self::POSTVAR);
        $pickedId = (int) (is_array($picked) ? reset($picked) : $picked);
        if ($pickedId > 0) {
            if (!in_array(\ilObject::_lookupType($pickedId, true), ['crs', 'grp'], true) || !EventCalendar::mayWriteGroup($this->userId(), $pickedId)) {
                $this->failure($this->txt(EventCalendar::groupCategory($pickedId) === 0 ? 'ev_group_add_off' : 'ev_group_add_no_right'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $refIds[] = $pickedId;
        }
        $objId = $this->gui->getSchoolObjId();
        $this->repo()->setGroups($objId, $refIds);
        $this->repo()->setRemindPreset($objId, (int) $form->getInput('remind_preset'));
        $this->success('ev_set_saved');
        $this->redirect('show');
    }
}
