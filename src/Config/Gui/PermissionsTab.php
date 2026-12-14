<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\AreaAccessService;
use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\CreatePermissionService;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\LabeledId;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Permissions": which roles may create and edit School Administration
 * objects, and in which containers. Applied only after confirmation.
 */
final class PermissionsTab extends ConfigTab
{
    private ?ContainerCatalog $containers = null;
    private ?RoleCatalog $roles = null;

    public function getId(): string
    {
        return 'permissions';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'confirm' => $this->confirm(),
            'apply' => $this->apply(),
            default => $this->show(),
        };
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $service = $this->service();
        $field = $this->ui->input()->field();
        return $this->form([
            'roles' => $field->section([
                'teachers' => $field->checkbox($this->txt('cfg_perm_teachers'), $this->txt('cfg_perm_teachers_info'))
                    ->withValue($service->includesTeachers()),
                'extra' => $this->roleSelect(
                    $this->txt('cfg_perm_extra_roles'),
                    $this->roleCatalog()->getGlobalRoles(),
                    $this->roleCatalog()->filterValid($service->getExtraRoles()),
                    $this->txt('cfg_roles_byline')
                ),
            ], $this->txt('cfg_perm_roles')),
            'containers' => $field->section([
                'extra' => $this->tagInput(
                    $this->txt('cfg_perm_extra_containers'),
                    $this->containerCatalog()->getLabels(),
                    $this->containerCatalog()->toLabels($this->containerCatalog()->filterValid($service->getExtraContainers())),
                    $this->txt('cfg_perm_extra_containers_info')
                ),
            ], $this->txt('cfg_perm_containers')),
        ]);
    }

    private function show(): string
    {
        return $this->info($this->txt('cfg_perm_info'))
            . $this->render($this->buildForm())
            . $this->renderStatus();
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form) . $this->renderStatus();
        }
        $this->service()->save(
            (bool) ($data['roles']['teachers'] ?? false),
            $this->roleCatalog()->filterValid($this->selectedRoleIds($data['roles']['extra'] ?? [])),
            $this->containerCatalog()->filterValid(LabeledId::decode($data['containers']['extra'] ?? []))
        );
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function renderStatus(): string
    {
        $service = $this->service();
        $roles = $this->roleCatalog()->filterValid($service->getRoles());
        $containers = $this->containerCatalog()->filterValid($service->getContainers());
        if ($roles === [] || $containers === []) {
            return $this->info($this->txt('cfg_perm_status_empty'));
        }
        $rows = [];
        foreach ($roles as $roleId) {
            foreach ($containers as $refId) {
                $role = $this->roleCatalog()->getTitle($roleId);
                $title = $this->containerCatalog()->getTitle($refId);
                $rows[] = [
                    'id' => $roleId . ':' . $refId,
                    'data' => [
                        'role' => ListTable::text($role),
                        'area' => $this->ui->link()->standard(ListTable::text($title), $this->containerCatalog()->getLink($refId)),
                        'create' => $service->canCreate($roleId, $refId),
                        'edit' => $service->hasTemplate($roleId, $refId),
                    ],
                    'sort' => ['role' => $role, 'area' => $title],
                ];
            }
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_perm_status', $this->txt('cfg_perm_status'), [
            'role' => $column->text($this->txt('cfg_role')),
            'area' => $column->link($this->txt('cfg_container')),
            'create' => $column->boolean($this->txt('cfg_perm_can_create'), $this->lng('yes'), $this->lng('no')),
            'edit' => $column->boolean($this->txt('cfg_perm_can_edit'), $this->lng('yes'), $this->lng('no')),
        ], $rows);
        return '<p>' . $this->e($this->txt('cfg_perm_status_info')) . '</p>'
            . $table->render()
            . $this->render($this->ui->button()->primary($this->txt('cfg_perm_apply'), $this->link('confirm')));
    }

    /** @return list<array{kind: string, role: int, ref: int}> */
    private function plan(): array
    {
        return $this->service()->plan(
            array_keys($this->roleCatalog()->getGlobalRoles()),
            array_keys($this->containerCatalog()->getContainers())
        );
    }

    private function confirmForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        return $this->ui->input()->container()->form()->standard($this->formAction('apply'), [
            'confirm' => $this->ui->input()->field()->checkbox($this->txt('cfg_apply_confirm'))->withRequired(true),
        ])->withSubmitLabel($this->txt('cfg_perm_apply'));
    }

    private function confirm(): string
    {
        $changes = $this->plan();
        if ($changes === []) {
            return $this->info($this->txt('cfg_apply_nothing'))
                . $this->render($this->ui->button()->standard($this->lng('back'), $this->link('show')));
        }
        $rows = [];
        foreach ($changes as $c) {
            $target = match ($c['kind']) {
                'template' => $c['ref'] === ROLE_FOLDER_ID
                    ? $this->txt('cfg_perm_global_template')
                    : $this->containerCatalog()->getTitle($c['ref']),
                'object' => \ilObject::_lookupTitle(\ilObject::_lookupObjId($c['ref'])),
                default => $this->containerCatalog()->getTitle($c['ref']),
            };
            $rows[] = [
                'id' => $c['kind'] . ':' . $c['role'] . ':' . $c['ref'],
                'data' => [
                    'role' => ListTable::text($this->roleCatalog()->getTitle($c['role'])),
                    'target' => ListTable::text($target),
                    'change' => ListTable::text($this->txt('cfg_perm_change_' . $c['kind'])),
                ],
            ];
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_perm_changes', $this->txt('cfg_changes'), [
            'role' => $column->text($this->txt('cfg_role')),
            'target' => $column->text($this->txt('cfg_perm_target')),
            'change' => $column->text($this->txt('cfg_change')),
        ], $rows, max(1, count($rows)));
        return $this->render($this->ui->messageBox()->confirmation($this->txt('cfg_perm_confirm')))
            . $table->render()
            . $this->render($this->confirmForm())
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('show')));
    }

    private function apply(): string
    {
        $form = $this->confirmForm();
        $data = $this->readForm($form);
        if ($data === null || empty($data['confirm'])) {
            $this->redirect('confirm');
        }
        $count = $this->service()->apply($this->plan());
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('cfg_applied'), $count), true);
        $this->redirect('show');
    }

    private function service(): CreatePermissionService
    {
        $db = $this->dic->database();
        $rbac = $this->dic->rbac();
        return new CreatePermissionService(
            new Settings(),
            new EntityRoleRepository($db),
            $rbac->review(),
            $rbac->admin(),
            $this->dic->repositoryTree(),
            new AreaAccessService($db, $rbac->review(), $rbac->admin())
        );
    }

    private function containerCatalog(): ContainerCatalog
    {
        return $this->containers ??= new ContainerCatalog($this->dic->database());
    }

    private function roleCatalog(): RoleCatalog
    {
        return $this->roles ??= new RoleCatalog($this->dic->rbac()->review());
    }
}
