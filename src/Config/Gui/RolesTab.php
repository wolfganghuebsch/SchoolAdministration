<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\UI\Html;

/**
 * Tab "Roles": assign ILIAS global roles to each entity.
 */
final class RolesTab extends ConfigTab
{
    private const BLOCKED = 'blocked';

    /** A role without access must never be one of these (else they lose the objects). */
    private const NEVER_BLOCKED = [Entity::TEACHERS, Entity::MANAGEMENT, Entity::PARENTS, Entity::COMPANIES];

    public function getId(): string
    {
        return 'roles';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'mail' => $this->toMailRights(),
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
        // roles that never see an object of the plugin, e.g. students (user decision 2026-12-18)
        $inputs[self::BLOCKED] = $this->roleSelect(
            $this->txt('cfg_roles_blocked'),
            $catalog->getGlobalRoles(),
            $catalog->filterValid((new \SchoolAdministration\Config\Settings())->getIntList(\ilObjSchoolAdministrationAccess::BLOCKED_ROLES)),
            $this->txt('cfg_roles_blocked_info')
        );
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
        $blocked = $catalog->filterValid($this->selectedRoleIds($data['roles'][self::BLOCKED] ?? []));
        $clash = [];
        foreach (self::NEVER_BLOCKED as $entity) {
            $ids = $catalog->filterValid($this->selectedRoleIds($data['roles'][$entity->value] ?? []));
            foreach (array_intersect($blocked, $ids) as $roleId) {
                $clash[$roleId] = \ilObject::_lookupTitle((int) $roleId);
            }
        }
        // refused: teachers, school management, parents or companies would lose every object
        if ($clash !== []) {
            $this->failure(sprintf($this->txt('cfg_roles_blocked_clash'), Html::e(implode(', ', $clash))));
            return $this->render($form);
        }
        foreach (Entity::cases() as $entity) {
            $ids = $catalog->filterValid($this->selectedRoleIds($data['roles'][$entity->value] ?? []));
            $this->repo()->setRoles($entity, $ids);
        }
        (new \SchoolAdministration\Config\Settings())->setIntList(\ilObjSchoolAdministrationAccess::BLOCKED_ROLES, $blocked);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    /** Whether a role may use the mails is set in ILIAS itself. */
    private function toMailRights(): never
    {
        $this->ctrl->redirectToURL(\SchoolAdministration\Config\PermissionLink::ofMail());
        exit;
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
