<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Absentismus › Access: who may use the module at all (on top of
 * the ILIAS permissions): all required roles, or any additional role.
 */
final class AccessTab extends ConfigTab
{
    public function getId(): string
    {
        return 'absaccess';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : Intro::html($this->plugin, 'abs_cfg_access_info') . $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new AbsentSettings();
        $roles = (new RoleCatalog($this->dic->rbac()->review()))->getGlobalRoles();
        $field = $this->ui->input()->field();
        return $this->form([
            'roles' => $field->section([
                'required' => $this->roleSelect($this->txt('abs_roles_required'), $roles, array_values(array_intersect($settings->requiredRoles(), array_keys($roles))), $this->txt('abs_roles_required_info')),
                'extra' => $this->roleSelect($this->txt('abs_roles_extra'), $roles, array_values(array_intersect($settings->extraRoles(), array_keys($roles))), $this->txt('abs_roles_extra_info')),
                'see_all' => $field->checkbox($this->txt('abs_extra_see_all'), $this->txt('abs_extra_see_all_info'))->withValue($settings->extraSeeAll()),
            ], $this->txt('cfg_tab_absaccess')),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        (new AbsentSettings())->saveAccess(
            $this->selectedRoleIds($data['roles']['required'] ?? []),
            $this->selectedRoleIds($data['roles']['extra'] ?? []),
            (bool) ($data['roles']['see_all'] ?? false)
        );
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
