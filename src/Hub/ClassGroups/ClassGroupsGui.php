<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub\ClassGroups;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Module\LockableEntry;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * Settings sub tab "Class groups" of an entry: native ILIAS groups chosen
 * with the repository tree picker (like Administration > Areas). Only the
 * references and class names are stored; members are read live.
 */
final class ClassGroupsGui
{
    public const COMMANDS = ['classes', 'saveClasses', 'editClass', 'saveClass'];

    private const PARAM_GROUP = 'group_ref';
    /** Namespace of the row actions of the class group table. */
    private const NS = 'xsa_cls';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;

    public function __construct(private readonly \ilSchoolAdministrationEntryGUI $gui)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'saveClasses' => $this->saveClasses(),
            'editClass' => $this->editClass(),
            'saveClass' => $this->saveClass(),
            default => $this->show(),
        };
    }

    /**
     * Legacy property form, because only it offers the repository tree
     * picker. Public: the entry GUI forwards the picker's async requests.
     */
    public function buildForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveClasses'));
        $form->setTitle($this->txt('tcd_set_classes'));
        $form->setDescription($this->txt('classes_info'));

        $input = new \ilRepositorySelector2InputGUI($this->txt('classes_groups'), 'groups', true, $form);
        $input->setInfo($this->txt('classes_groups_info'));
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp']);
        $explorer->setSelectableTypes(['grp']);
        $current = array_keys($this->repo()->getByEntry($this->entryId()));
        foreach ($current as $refId) {
            $explorer->setPathOpen($refId);
        }
        $input->setValue($current);
        $form->addItem($input);

        if ($this->isLocked()) {
            $input->setDisabled(true);
        } else {
            $form->addCommandButton('saveClasses', $this->dic->language()->txt('save'));
        }
        return $form;
    }

    private function isLocked(): bool
    {
        $module = $this->gui->getModule();
        return $module instanceof LockableEntry && $module->isLocked($this->gui->getEntry());
    }

    private function show(): string
    {
        return $this->buildForm()->getHTML() . $this->renderTable();
    }

    private function saveClasses(): string
    {
        $form = $this->buildForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML() . $this->renderTable();
        }
        $refIds = array_values(array_filter(
            array_map('intval', (array) ($form->getInput('groups') ?: [])),
            fn(int $refId) => $this->isGroup($refId)
        ));
        $this->repo()->saveSelection(
            $this->entryId(),
            $refIds,
            static fn(int $refId) => ClassNames::suggest(\ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)))
        );
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->ctrl->redirect($this->gui, 'classes');
    }

    private function renderTable(): string
    {
        $groups = $this->repo()->getByEntry($this->entryId());
        if ($groups === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('classes_none')));
        }
        $records = [];
        foreach ($groups as $refId => $className) {
            $exists = $this->isGroup($refId);
            $title = $exists ? \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) : $this->txt('classes_group_deleted');
            $records[] = [
                'id' => (string) $refId,
                'data' => [
                    'group' => $exists
                        ? $this->render($this->ui->link()->standard(ListTable::text($title), \ilLink::_getStaticLink($refId)))
                        : ListTable::text($title),
                    'members' => $exists
                        ? \ilGroupParticipants::_getInstanceByObjId(\ilObject::_lookupObjId($refId))->getCountMembers()
                        : 0,
                    'class' => ListTable::text($className),
                ],
                'sort' => ['group' => $title, 'class' => $className],
                'disabled' => $this->isLocked() ? ['edit'] : [],
            ];
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_class_groups', $this->txt('classes_table'), [
            'group' => $column->text($this->txt('classes_group')),
            'members' => $column->number($this->txt('classes_members')),
            'class' => $column->text($this->txt('classes_name')),
        ], $records))->withRowAction('edit', $this->txt('classes_edit_name'), $this->ctrl->getLinkTarget($this->gui, 'editClass'), self::NS);
        return '<p>' . htmlspecialchars($this->txt('classes_table_info'), ENT_QUOTES, 'UTF-8') . '</p>' . $table->render();
    }

    private function classForm(int $refId, string $name): StandardForm
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, $refId);
        $action = $this->ctrl->getFormAction($this->gui, 'saveClass');
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, null);
        $field = $this->ui->input()->field();
        return $this->ui->input()->container()->form()->standard($action, [
            'class' => $field->section([
                'name' => $field->text($this->txt('classes_name'), $this->txt('classes_name_info'))
                    ->withRequired(true)
                    ->withMaxLength(255)
                    ->withValue($name),
            ], Html::e(\ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)))),
        ]);
    }

    private function editClass(): string
    {
        $refId = $this->requireGroup();
        return $this->render($this->classForm($refId, $this->repo()->getByEntry($this->entryId())[$refId]))
            . $this->render($this->ui->button()->standard($this->dic->language()->txt('cancel'), $this->ctrl->getLinkTarget($this->gui, 'classes')));
    }

    private function saveClass(): string
    {
        $refId = $this->requireGroup();
        $form = $this->classForm($refId, '')->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->render($form);
        }
        $this->repo()->setClassName($this->entryId(), $refId, (string) $data['class']['name']);
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->ctrl->redirect($this->gui, 'classes');
    }

    /** Group ref id from a row action or the form; must be a class group of the entry. */
    private function requireGroup(): int
    {
        $refId = ListTable::getRequestedId(self::NS);
        $query = $this->dic->http()->wrapper()->query();
        if ($refId === 0 && $query->has(self::PARAM_GROUP)) {
            $refId = $query->retrieve(self::PARAM_GROUP, $this->dic->refinery()->kindlyTo()->int());
        }
        if (!array_key_exists($refId, $this->repo()->getByEntry($this->entryId()))) {
            $this->ctrl->redirect($this->gui, 'classes');
        }
        return $refId;
    }

    private function isGroup(int $refId): bool
    {
        return $refId > 0
            && $this->dic->repositoryTree()->isInTree($refId)
            && \ilObject::_lookupType($refId, true) === 'grp';
    }

    private function entryId(): int
    {
        return $this->gui->getEntry()->id;
    }

    private function repo(): ClassGroupRepository
    {
        return new ClassGroupRepository($this->dic->database());
    }

    private function txt(string $key): string
    {
        return $this->gui->getPlugin()->txt($key);
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }
}
