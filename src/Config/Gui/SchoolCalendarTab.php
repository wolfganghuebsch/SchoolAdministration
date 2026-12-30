<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\Settings;
use SchoolAdministration\Events\EventCalendar;
use SchoolAdministration\School\Gui\EventSettingsTab;
use SchoolAdministration\UI\Html;

/**
 * General › Schulkalender (user decisions 2026-12-18): the central calendar
 * of the school is the calendar of one ILIAS group or course (picked in the
 * repository tree) or one public calendar of ILIAS. In tab "Termine" of an
 * object an appointment can also be written there (only by persons who may
 * add appointments there in ILIAS).
 */
final class SchoolCalendarTab extends ConfigTab
{
    private const KIND = 'kind';
    private const PUBLIC = 'public_cal';

    public function getId(): string
    {
        return 'schoolcal';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            default => $this->buildForm()->getHTML(),
        };
    }

    private function kind(): string
    {
        $settings = new Settings();
        if ($settings->getInt(EventCalendar::SETTING_PUBLIC) > 0) {
            return 'public';
        }
        return $settings->getInt(EventCalendar::SETTING) > 0 ? 'group' : 'none';
    }

    private function currentGroup(): string
    {
        $refId = (new Settings())->getInt(EventCalendar::SETTING);
        if ($refId <= 0) {
            return $this->txt('cfg_schoolcal_none');
        }
        if (!\ilObject::_exists($refId, true) || \ilObject::_isInTrash($refId)) {
            return $this->txt('ev_group_gone');
        }
        $title = \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) . ' (' . $this->lng('obj_' . \ilObject::_lookupType($refId, true)) . ')';
        return EventCalendar::groupCategory($refId) > 0 ? $title : $title . ' – ' . $this->txt('ev_group_add_off');
    }

    private function buildForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setTitle($this->txt('cfg_schoolcal'));

        $kind = new \ilRadioGroupInputGUI($this->txt('cfg_schoolcal'), self::KIND);
        $kind->setValue($this->kind());

        $none = new \ilRadioOption($this->txt('cfg_schoolcal_kind_none'), 'none');
        $kind->addOption($none);

        $group = new \ilRadioOption($this->txt('cfg_schoolcal_kind_group'), 'group');
        $group->setInfo($this->txt('cfg_schoolcal_info'));
        $now = new \ilNonEditableValueGUI($this->txt('cfg_schoolcal_current'), 'current');
        $now->setValue($this->currentGroup());
        $group->addSubItem($now);
        $group->addSubItem(EventSettingsTab::picker($this->plugin, $form, $this->txt('cfg_schoolcal_pick'), $this->txt('cfg_schoolcal_pick_info')));
        $kind->addOption($group);

        $public = new \ilRadioOption($this->txt('cfg_schoolcal_kind_public'), 'public');
        $calendars = EventCalendar::publicCalendars();
        $public->setInfo($this->txt($calendars === [] ? 'cfg_schoolcal_public_empty' : 'cfg_schoolcal_public_info'));
        if ($calendars !== []) {
            $select = new \ilSelectInputGUI($this->txt('cfg_schoolcal_public'), self::PUBLIC);
            $select->setOptions(Html::options($calendars));
            $select->setValue((string) EventCalendar::schoolPublic());
            $public->addSubItem($select);
        } else {
            $public->setDisabled(true);
        }
        $kind->addOption($public);
        $form->addItem($kind);

        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    private function save(): string
    {
        $form = $this->buildForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $settings = new Settings();
        $kind = (string) $form->getInput(self::KIND);
        if ($kind === 'public') {
            $catId = (int) $form->getInput(self::PUBLIC);
            if (!array_key_exists($catId, EventCalendar::publicCalendars())) {
                $this->failure($this->txt('cfg_schoolcal_choose_public'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $settings->set(EventCalendar::SETTING_PUBLIC, (string) $catId);
            $settings->set(EventCalendar::SETTING, '0');
        } elseif ($kind === 'group') {
            $picked = $form->getInput(EventSettingsTab::POSTVAR);
            $refId = (int) (is_array($picked) ? reset($picked) : $picked);
            // nothing picked: the group chosen before stays
            $refId = $refId > 0 ? $refId : $settings->getInt(EventCalendar::SETTING);
            if ($refId <= 0 || !in_array(\ilObject::_lookupType($refId, true), ['crs', 'grp'], true)) {
                $this->failure($this->txt('cfg_schoolcal_choose'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            if (EventCalendar::groupCategory($refId) === 0) {
                $this->failure($this->txt('ev_group_add_off'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $settings->set(EventCalendar::SETTING, (string) $refId);
            $settings->set(EventCalendar::SETTING_PUBLIC, '0');
        } else {
            $settings->set(EventCalendar::SETTING, '0');
            $settings->set(EventCalendar::SETTING_PUBLIC, '0');
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
