<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupSetup;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\School\Gui\EventSettingsTab;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * General › Zuordnung (user decision 2026-12-26, "er gehört immer zu seiner
 * gruppe"): every object belongs to one ILIAS group or course for good.
 * Teachers set it up in the group; only here an object made in the
 * repository gets its group, or a wrong one is corrected.
 */
final class AssignTab extends ConfigTab
{
    private const NS = 'xsa_assign';
    private const PARAM = 'xsa_assign_id';

    public function getId(): string
    {
        return 'assign';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'edit' => $this->edit(),
            'save' => $this->save(),
            default => $this->show(),
        };
    }

    private function setup(): GroupSetup
    {
        return new GroupSetup($this->dic);
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'cfg_assign_info');
        $objects = $this->setup()->objects();
        if ($objects === []) {
            return $html . $this->info($this->txt('cfg_assign_none'));
        }
        $records = [];
        foreach ($objects as $objId => $object) {
            $refId = GroupLink::aliveRef($objId);
            $parent = (int) $this->dic->repositoryTree()->getParentId($refId);
            $group = $object['group'] > 0 ? $this->groupTitle($object['group']) : '';
            $records[] = [
                'id' => (string) $objId,
                'data' => [
                    'object' => $this->ui->link()->standard(ListTable::text($object['title']), \ilLink::_getLink($refId, \ilSchoolAdministrationPlugin::ID)),
                    'place' => ListTable::text($this->placeTitle($parent)),
                    'group' => $group !== '' ? ListTable::text($group) : '<strong>' . $this->e($this->txt('cfg_assign_open')) . '</strong>',
                ],
            ];
        }
        $column = $this->ui->table()->column();
        // no sorting: the objects without a group stay on top
        return $html . (new ListTable('xsa_assign', $this->txt('cfg_tab_assign'), [
            'object' => $column->link($this->txt('cfg_assign_object'))->withIsSortable(false),
            'place' => $column->text($this->txt('cfg_assign_place'))->withIsSortable(false),
            'group' => $column->text($this->txt('cfg_assign_group'))->withIsSortable(false),
        ], $records))
            ->withRowAction('edit', $this->txt('cfg_assign_action'), $this->link('edit'), self::NS)
            ->render();
    }

    private function groupTitle(int $refId): string
    {
        return \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) . ' (' . $this->lng('obj_' . \ilObject::_lookupType($refId, true)) . ')';
    }

    private function placeTitle(int $refId): string
    {
        return $refId === (int) ROOT_FOLDER_ID ? $this->lng('repository') : \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId));
    }

    /** The object of the request, 0 if it does not exist or is in the trash. */
    private function requestedId(): int
    {
        $id = ListTable::getRequestedId(self::NS);
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM);
        return isset($this->setup()->objects()[$id]) ? $id : 0;
    }

    private function groupForm(int $objId): \ilPropertyFormGUI
    {
        $object = $this->setup()->objects()[$objId];
        // also for the requests of the tree, they come back to this object
        $this->ctrl->setParameter($this->gui, self::PARAM, $objId);
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setTitle(sprintf($this->txt('cfg_assign_title'), $this->e($object['title'])));
        $now = new \ilNonEditableValueGUI($this->txt('cfg_assign_now'), 'now');
        $now->setValue($object['group'] > 0 ? $this->groupTitle($object['group']) : $this->txt('cfg_assign_open'));
        $form->addItem($now);
        $picker = EventSettingsTab::picker($this->plugin, $form, $this->txt('cfg_assign_pick'), $this->txt('cfg_assign_pick_info'));
        $picker->setRequired(true);
        if ($object['group'] > 0) {
            $picker->setValue($object['group']);
            $picker->getExplorerGUI()->setPathOpen($object['group']);
        }
        $form->addItem($picker);
        $form->addCommandButton($this->cmd('save'), $this->txt('cfg_assign_save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function edit(): string
    {
        $objId = $this->requestedId();
        if ($objId === 0) {
            $this->redirect('show');
        }
        return $this->groupForm($objId)->getHTML();
    }

    private function save(): string
    {
        $objId = $this->requestedId();
        if ($objId === 0 || $this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('show');
        }
        $form = $this->groupForm($objId);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $group = (int) $form->getInput(EventSettingsTab::POSTVAR);
        $problem = $this->setup()->problemOfGroup($objId, $group, $this->plugin);
        if ($problem !== null) {
            $this->failure($this->txt($problem));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->setup()->assign($objId, $group);
        $message = $this->dic->ui()->mainTemplate();
        $message->setOnScreenMessage('success', sprintf(
            $this->txt('cfg_assign_saved'),
            $this->e(\ilObject::_lookupTitle($objId)),
            $this->e(\ilObject::_lookupTitle(\ilObject::_lookupObjId($group)))
        ), true);
        if (!in_array(true, GroupStaff::of($group), true)) {
            $message->setOnScreenMessage('info', $this->txt('cfg_assign_no_class_teacher'), true);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $this->redirect('show');
    }
}
