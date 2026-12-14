<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\RoleCatalog;

/**
 * Tab "Roles": assign ILIAS global roles to each entity.
 */
final class RolesTab extends ConfigTab
{
    public function getId(): string
    {
        return 'roles';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            default => $this->show(),
        };
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $catalog = $this->catalog();
        $current = $this->repo()->getAll();
        $inputs = [];
        foreach (Entity::cases() as $entity) {
            $inputs[$entity->value] = $this->roleSelect(
                $this->txt($entity->langKey()),
                $catalog->getGlobalRoles(),
                $catalog->filterValid($current[$entity->value]),
                $this->txt($entity->langKey() . '_info') . ' ' . $this->txt('cfg_roles_byline')
            );
        }
        return $this->form([
            'roles' => $this->ui->input()->field()->section($inputs, $this->txt('cfg_tab_roles'), $this->txt('cfg_roles_info')),
        ]);
    }

    private function show(): string
    {
        return $this->render($this->buildForm());
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $catalog = $this->catalog();
        foreach (Entity::cases() as $entity) {
            $ids = $catalog->filterValid($this->selectedRoleIds($data['roles'][$entity->value] ?? []));
            $this->repo()->setRoles($entity, $ids);
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function repo(): EntityRoleRepository
    {
        return new EntityRoleRepository($this->dic->database());
    }

    private function catalog(): RoleCatalog
    {
        return new RoleCatalog($this->dic->rbac()->review());
    }
}
