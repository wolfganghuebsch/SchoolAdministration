<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityAreaRepository;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Config\PermissionLink;
use SchoolAdministration\Config\PluginName;
use SchoolAdministration\Hub\ClassFolder;
use SchoolAdministration\Hub\GroupSetup;
use SchoolAdministration\Hub\Placement;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\Todo\TodoGroups;

/**
 * Tab "Areas": per user group outside the school (companies, parents) the
 * home area, i.e. the category where the modules create their ILIAS
 * groups, chosen with the repository tree picker
 * (ilRepositorySelector2InputGUI, as in core, e.g. the OER harvester
 * settings). The plugin changes no permissions of anything that exists and
 * no start pages: permissions are given in the ILIAS administration, start
 * pages by each module (user decision 2026-12-16). Only the folder for the
 * objects can be made here, after a page that shows and lets choose its
 * place and who may open it (user decision 2026-12-28).
 */
final class AreasTab extends ConfigTab
{
    /** The one picker "Bereich für Externe" (parents and companies). */
    private const POSTVAR = 'external_home';
    /** Folder of the objects made with the tab "Schulias" of a group (user decision 2026-12-26). */
    private const FOLDER = 'class_folder';

    /** Place the groups for to-dos come from (user message 2026-12-29). */
    private const TODO = 'todo_area';

    private const PARENT = 'folder_parent';
    private const TITLE = 'folder_title';
    private const ROLE = 'folder_role_';

    /** Where a new object is made: tab of groups, repository or both (user decision 2026-12-26). */
    private const PLACEMENT = 'placement';

    private ?ContainerCatalog $containers = null;

    public function getId(): string
    {
        return 'areas';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'create' => $this->showCreate(),
            'make' => $this->make(),
            'rights' => $this->toRights(),
            default => $this->show(),
        };
    }

    /** The form for the async requests of the tree pickers. */
    public function buildFormForPostVar(string $postVar): \ilPropertyFormGUI
    {
        return $postVar === self::PARENT ? $this->createForm() : $this->buildForm();
    }

    /**
     * Legacy property form, because only it offers the repository tree
     * picker. Under every picker the current choice is shown as a path.
     */
    private function buildForm(): \ilPropertyFormGUI
    {
        $repo = $this->areaRepo();
        $catalog = $this->containerCatalog();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setShowTopButtons(false);
        $placement = new \ilRadioGroupInputGUI($this->txt('cfg_place'), self::PLACEMENT);
        $placement->setInfo($this->txt('cfg_place_info'));
        $placement->setRequired(true);
        foreach ([Placement::TAB, Placement::REPOSITORY, Placement::BOTH] as $option) {
            $placement->addOption(new \ilRadioOption($this->txt('cfg_place_' . $option), $option, $this->txt('cfg_place_' . $option . '_info')));
        }
        $placement->setValue((string) Placement::instance()->current());
        $form->addItem($placement);

        // ONE area for parents and companies: "Bereich für Externe" (user decision 2026-12-18)
        $home = null;
        $other = null;
        foreach (Entity::withAreas() as $entity) {
            $candidate = $repo->getHomeArea($entity);
            if ($candidate === null || !$catalog->isCategory($candidate)) {
                continue;
            }
            if ($home === null) {
                $home = $candidate;
            } elseif ($candidate !== $home) {
                $other = $candidate;
            }
        }
        $input = new \ilRepositorySelector2InputGUI($this->txt('cfg_areas_external'), self::POSTVAR, false, $form);
        $info = $this->e($this->txt('cfg_areas_external_info')) . '<br>' . $this->e($this->txt('cfg_areas_chosen')) . ': ' . $this->path($home);
        // saved before 2026-12-18: parents had an area of their own
        if ($other !== null) {
            $info .= '<br><strong>' . sprintf($this->e($this->txt('cfg_areas_two')), $this->path($other)) . '</strong>';
        }
        $input->setInfo($info);
        $input->setRequired(false);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat']);
        $explorer->setSelectableTypes(['cat']);
        if ($home !== null) {
            $explorer->setPathOpen($home);
        }
        $input->setValue($home ?? '');
        $form->addItem($input);

        $folder = (new Settings())->getInt(GroupSetup::SETTING_FOLDER);
        $folder = $folder > 0 && $catalog->isCategory($folder) ? $folder : null;
        $classes = new \ilRepositorySelector2InputGUI($this->txt('cfg_areas_classes'), self::FOLDER, false, $form);
        $classes->setInfo($this->e($this->txt('cfg_areas_classes_info')) . '<br>' . $this->e($this->txt('cfg_areas_chosen')) . ': ' . $this->path($folder)
            . ($folder !== null ? ' · ' . $this->render($this->ui->link()->standard($this->txt('fld_rights'), PermissionLink::ofCategory($folder))) : ''));
        $classes->setRequired(false);
        $explorer = $classes->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat']);
        $explorer->setSelectableTypes(['cat']);
        if ($folder !== null) {
            $explorer->setPathOpen($folder);
        }
        $classes->setValue($folder ?? '');
        $form->addItem($classes);
        $form->addItem($this->todoArea($form));
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    /** Optional: teachers find groups and courses for a to-do only in this place. */
    private function todoArea(\ilPropertyFormGUI $form): \ilRepositorySelector2InputGUI
    {
        $area = TodoGroups::area();
        $alive = TodoGroups::isAlive($area);
        $chosen = $this->e($this->txt($area > 0 ? 'cfg_areas_todo_gone' : 'cfg_areas_todo_all'));
        if ($alive) {
            $chosen = $this->render($this->ui->link()->standard(
                \ilObject::_lookupTitle(\ilObject::_lookupObjId($area)),
                \ilLink::_getStaticLink($area, \ilObject::_lookupType($area, true))
            ));
        }
        $input = new \ilRepositorySelector2InputGUI($this->txt('cfg_areas_todo'), self::TODO, false, $form);
        $input->setInfo($this->e($this->txt('cfg_areas_todo_info')) . '<br>' . $this->e($this->txt('cfg_areas_chosen')) . ': ' . $chosen);
        $input->setRequired(false);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', ...TodoGroups::AREA_TYPES]);
        $explorer->setSelectableTypes(TodoGroups::AREA_TYPES);
        if ($alive) {
            $explorer->setPathOpen($area);
        }
        $input->setValue($alive ? $area : '');
        return $input;
    }

    /** "Magazin › …" with a link, or "noch keiner". */
    private function path(?int $refId): string
    {
        if ($refId === null || !$this->containerCatalog()->exists($refId)) {
            return $this->e($this->txt('cfg_areas_not_chosen'));
        }
        return $this->render($this->ui->link()->standard(
            $this->containerCatalog()->getTitle($refId),
            $this->containerCatalog()->getLink($refId)
        ));
    }

    private function show(?\ilPropertyFormGUI $form = null): string
    {
        return Intro::html($this->plugin, 'cfg_areas_info') . ($form ?? $this->buildForm())->getHTML();
    }

    private function save(): string
    {
        $form = $this->buildForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($form);
        }
        Placement::instance()->save((string) $form->getInput(self::PLACEMENT));
        $catalog = $this->containerCatalog();
        $home = (int) $form->getInput(self::POSTVAR);
        // stored for both groups: the modules read it per group
        foreach (Entity::withAreas() as $entity) {
            $this->areaRepo()->saveHomeArea($entity, $catalog->isCategory($home) ? $home : null);
        }
        $folder = (int) $form->getInput(self::FOLDER);
        (new Settings())->set(GroupSetup::SETTING_FOLDER, (string) ($catalog->isCategory($folder) ? $folder : 0));
        $todo = (int) $form->getInput(self::TODO);
        (new Settings())->set(TodoGroups::SETTING_AREA, (string) (TodoGroups::isAlive($todo) ? $todo : 0));
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    /** Page before the folder is made: place, name and who may see and open it. Nothing happens without the button. */
    private function createForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('make'));
        $form->setShowTopButtons(false);
        $form->setTitle($this->txt('fld_title'));
        $form->setDescription($this->e($this->txt('fld_info')));

        $parent = new \ilRepositorySelector2InputGUI($this->txt('fld_place'), self::PARENT, false, $form);
        $parent->setInfo($this->e($this->txt('fld_place_info')));
        $parent->setRequired(true);
        $parent->setTitleModifier(fn($id): string => (int) $id === (int) ROOT_FOLDER_ID
            ? $this->lng('repository')
            : \ilObject::_lookupTitle(\ilObject::_lookupObjId((int) $id)));
        $explorer = $parent->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat']);
        $explorer->setSelectableTypes(['root', 'cat']);
        $parent->setValue(ROOT_FOLDER_ID);
        $form->addItem($parent);

        $title = new \ilTextInputGUI($this->txt('fld_name'), self::TITLE);
        $title->setRequired(true);
        $title->setMaxLength(100);
        $title->setValue(PluginName::get());
        $form->addItem($title);

        $header = new \ilFormSectionHeaderGUI();
        $header->setTitle($this->txt('fld_who'));
        $header->setInfo($this->e($this->txt('fld_who_info')));
        $form->addItem($header);
        foreach ((new ClassFolder($this->dic))->roles() as $roleId => $entities) {
            $box = new \ilCheckboxInputGUI(Html::e(\ilObject::_lookupTitle($roleId)), self::ROLE . $roleId);
            $reasons = array_unique(array_map(fn(Entity $e): string => $this->txt('fld_why_' . $e->value), $entities));
            $box->setInfo($this->e(implode(' ', $reasons)));
            $box->setChecked(true);
            $form->addItem($box);
        }
        $form->addCommandButton($this->cmd('make'), $this->txt('fld_make'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function showCreate(): string
    {
        // the roles of the page come from General › Roles
        if ((new \SchoolAdministration\Config\EntityRoleRepository($this->dic->database()))->getRoles(Entity::TEACHERS) === []) {
            $this->failure($this->txt('fld_roles_first'), true);
            $this->ctrl->redirect($this->gui, 'roles_show');
        }
        if ((new GroupSetup($this->dic))->folder() > 0) {
            $this->redirect('show');
        }
        return $this->createForm()->getHTML();
    }

    private function make(): string
    {
        // e.g. a double click or a second administrator
        if ((new GroupSetup($this->dic))->folder() > 0) {
            $this->redirect('show');
        }
        $form = $this->createForm();
        $valid = $form->checkInput();
        $service = new ClassFolder($this->dic);
        $parent = (int) $form->getInput(self::PARENT);
        $title = trim((string) $form->getInput(self::TITLE));
        if ($valid && !$service->isPlace($parent)) {
            $form->getItemByPostVar(self::PARENT)->setAlert($this->txt('fld_place_wrong'));
            $valid = false;
        } elseif ($valid && $service->isTaken($parent, $title)) {
            $form->getItemByPostVar(self::TITLE)->setAlert($this->txt('fld_taken'));
            $valid = false;
        }
        if (!$valid) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $roles = array_values(array_filter(
            array_keys($service->roles()),
            static fn(int $roleId): bool => (bool) $form->getInput(self::ROLE . $roleId)
        ));
        $service->create($parent, $title, $roles);
        $this->success('fld_made');
        $this->redirect('show');
    }

    /** The page "Rechte" of the folder in ILIAS. */
    private function toRights(): never
    {
        $folder = (new GroupSetup($this->dic))->folder();
        if ($folder === 0) {
            $this->redirect('show');
        }
        $this->ctrl->redirectToURL(PermissionLink::ofCategory($folder));
        exit;
    }

    private function areaRepo(): EntityAreaRepository
    {
        return new EntityAreaRepository($this->dic->database());
    }

    private function containerCatalog(): ContainerCatalog
    {
        return $this->containers ??= new ContainerCatalog($this->dic->database());
    }
}
