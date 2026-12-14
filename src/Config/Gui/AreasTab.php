<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\AreaAccessService;
use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityAreaRepository;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Areas": home area, start page and further containers per entity,
 * chosen with the repository tree picker (ilRepositorySelector2InputGUI,
 * as in core, e.g. the OER harvester settings). Saving only stores the
 * configuration; permissions and start pages are written when the
 * administrator confirms "Apply". The modules' native groups are created
 * in the home areas on explicit request ("Create groups").
 */
final class AreasTab extends ConfigTab
{
    private ?ContainerCatalog $containers = null;
    private ?RoleCatalog $roles = null;

    /** Query parameter naming the user group of a form. */
    private const ENTITY_PARAM = 'xsa_entity';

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
            'confirm' => $this->confirm(),
            'apply' => $this->apply(),
            default => $this->show(),
        };
    }

    /**
     * Form of the user group a picker's async request belongs to (the
     * post variables start with the group, e.g. "companies_home").
     */
    public function buildFormForPostVar(string $postVar): \ilPropertyFormGUI
    {
        foreach (Entity::withAreas() as $entity) {
            if (str_starts_with($postVar, $entity->value . '_')) {
                return $this->buildForm($entity);
            }
        }
        return $this->buildForm(Entity::withAreas()[0]);
    }

    /**
     * Legacy property form of one user group, because only it offers the
     * repository tree picker (ilRepositorySelector2InputGUI, as in core,
     * e.g. the OER harvester settings). Under every picker the current
     * choice is shown as a path, like core does with ilPathGUI.
     */
    private function buildForm(Entity $entity): \ilPropertyFormGUI
    {
        $repo = $this->areaRepo();
        $catalog = $this->containerCatalog();
        $prefix = $entity->value . '_';

        $form = new \ilPropertyFormGUI();
        $this->ctrl->setParameter($this->gui, self::ENTITY_PARAM, $entity->value);
        $form->setFormAction($this->formAction('save'));
        $this->ctrl->setParameter($this->gui, self::ENTITY_PARAM, null);
        $form->setDescription($this->txt($entity->langKey() . '_info'));
        $form->setShowTopButtons(false);

        $home = $repo->getHomeArea($entity);
        $home = $home !== null && $catalog->isCategory($home) ? $home : null;
        $form->addItem($this->picker(
            $form,
            $prefix . 'home',
            $this->txt('cfg_areas_home'),
            $this->withChoice($this->txt('cfg_areas_home_info'), $this->paths($home !== null ? [$home] : [])),
            ['cat'],
            ['root', 'cat'],
            false,
            $home !== null ? [$home] : []
        ));

        if ($entity === Entity::COMPANIES) {
            // per consultation day the group and pool are created in the entry
            // (Set up booking); the default start page is in the module tab (Defaults)
            $form->addCommandButton($this->cmd('save'), $this->lng('save'));
            return $form;
        }

        $mode = new \ilRadioGroupInputGUI($this->txt('cfg_areas_start'), $prefix . 'start_mode');
        $mode->setInfo($this->txt('cfg_areas_start_info'));
        $dashboard = new \ilRadioOption($this->txt('cfg_areas_start_dashboard'), EntityAreaRepository::START_DASHBOARD);
        $mode->addOption($dashboard);
        $homeOption = new \ilRadioOption($this->txt('cfg_areas_start_home'), EntityAreaRepository::START_HOME);
        $homeOption->setInfo($this->withChoice('', $this->paths($home !== null ? [$home] : [])));
        $mode->addOption($homeOption);
        $plugin = new \ilRadioOption($this->txt('cfg_areas_start_plugin'), EntityAreaRepository::START_PLUGIN);
        $plugin->setInfo($this->txt('cfg_areas_start_plugin_info'));
        $plugin->setDisabled(true);
        $mode->addOption($plugin);
        $other = new \ilRadioOption($this->txt('cfg_areas_start_other'), EntityAreaRepository::START_OTHER);
        $start = $repo->getStartPage($entity);
        $start = $start !== null ? $catalog->filterValid([$start]) : [];
        $other->addSubItem($this->picker(
            $form,
            $prefix . 'start',
            $this->txt('cfg_areas_start_container'),
            $this->withChoice($this->txt('cfg_areas_start_container_info'), $this->paths($start)),
            ContainerCatalog::TYPES,
            ['root', 'cat', 'crs', 'grp'],
            false,
            $start
        ));
        $mode->addOption($other);
        $current = $repo->getStartMode($entity);
        $mode->setValue($current === EntityAreaRepository::START_PLUGIN ? EntityAreaRepository::START_DASHBOARD : $current);
        $form->addItem($mode);

        $containers = $catalog->filterValid($repo->getContainers($entity));
        $form->addItem($this->picker(
            $form,
            $prefix . 'containers',
            $this->txt('cfg_areas_containers'),
            $this->withChoice($this->txt('cfg_areas_containers_info'), $this->paths($containers)),
            ContainerCatalog::TYPES,
            ['root', 'cat', 'crs', 'grp'],
            true,
            $containers
        ));
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    /**
     * Repository tree picker like in core (ilCronOerHarvester).
     *
     * @param list<string> $selectable types that can be picked
     * @param list<string> $shown      types shown in the tree
     * @param list<int>    $value      selected ref ids
     */
    private function picker(
        \ilPropertyFormGUI $form,
        string $postVar,
        string $title,
        string $info,
        array $selectable,
        array $shown,
        bool $multi,
        array $value
    ): \ilRepositorySelector2InputGUI {
        $input = new \ilRepositorySelector2InputGUI($title, $postVar, $multi, $form);
        $input->setInfo($info);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList($shown);
        $explorer->setSelectableTypes($selectable);
        foreach ($value as $refId) {
            $explorer->setPathOpen($refId);
        }
        $input->setValue($multi ? $value : ($value[0] ?? ''));
        return $input;
    }

    /** Info text plus the current choice ("Chosen: ILIAS › Companies"). */
    private function withChoice(string $info, string $paths): string
    {
        return ($info !== '' ? $this->e($info) . '<br>' : '')
            . $this->e($this->txt('cfg_areas_chosen')) . ': ' . $paths;
    }

    /**
     * Readable paths with links, as core shows locations (ilPathGUI, e.g.
     * in the search results), or "Not chosen".
     *
     * @param list<int> $refIds
     */
    private function paths(array $refIds): string
    {
        $paths = [];
        foreach ($refIds as $refId) {
            if (!$this->containerCatalog()->exists($refId)) {
                continue;
            }
            $path = new \ilPathGUI();
            $path->enableTextOnly(false);
            $path->setUseImages(false);
            $path->enableHideLeaf(false);
            $paths[] = $path->getPath(ROOT_FOLDER_ID, $refId);
        }
        return $paths === []
            ? $this->e($this->txt('cfg_areas_not_chosen'))
            : implode('<br>', $paths);
    }

    private function show(?Entity $failed = null, ?\ilPropertyFormGUI $failedForm = null): string
    {
        $html = $this->info($this->txt('cfg_areas_info'));
        foreach (Entity::withAreas() as $entity) {
            $form = $entity === $failed && $failedForm !== null ? $failedForm : $this->buildForm($entity);
            $html .= $this->render($this->ui->panel()->standard(
                $this->txt($entity->langKey()),
                $this->ui->legacy($form->getHTML())
            ));
        }
        return $html . $this->renderStatus();
    }

    private function save(): string
    {
        $value = $this->dic->http()->wrapper()->query()->has(self::ENTITY_PARAM)
            ? $this->dic->http()->wrapper()->query()->retrieve(self::ENTITY_PARAM, $this->dic->refinery()->kindlyTo()->string())
            : '';
        $entity = Entity::tryFrom($value);
        if ($entity === null || !in_array($entity, Entity::withAreas(), true)) {
            $this->redirect('show');
        }
        $prefix = $entity->value . '_';
        $form = $this->buildForm($entity);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($entity, $form);
        }
        $catalog = $this->containerCatalog();
        $home = (int) $form->getInput($prefix . 'home');
        if ($entity === Entity::COMPANIES) {
            $this->areaRepo()->saveHomeArea($entity, $catalog->isCategory($home) ? $home : null);
            $this->areaRepo()->save($entity, null, []);
            $this->areaRepo()->saveStartMode($entity, EntityAreaRepository::START_DASHBOARD);
            $this->success('cfg_saved');
            $this->redirect('show');
        }
        $mode = (string) $form->getInput($prefix . 'start_mode');
        if (!in_array($mode, [EntityAreaRepository::START_DASHBOARD, EntityAreaRepository::START_HOME, EntityAreaRepository::START_OTHER], true)) {
            $mode = EntityAreaRepository::START_DASHBOARD;
        }
        $start = $mode === EntityAreaRepository::START_OTHER
            ? $catalog->filterValid([(int) $form->getInput($prefix . 'start')])
            : [];
        if ($mode === EntityAreaRepository::START_OTHER && $start === []) {
            $mode = EntityAreaRepository::START_DASHBOARD;
        }
        $containers = $catalog->filterValid(array_map(
            'intval',
            (array) ($form->getInput($prefix . 'containers') ?: [])
        ));
        $this->areaRepo()->saveHomeArea($entity, $catalog->isCategory($home) ? $home : null);
        $this->areaRepo()->save($entity, $start[0] ?? null, $containers);
        $this->areaRepo()->saveStartMode($entity, $mode);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    /**
     * Status of every role of every entity on its areas.
     */
    private function renderStatus(): string
    {
        $service = $this->accessService();
        $rows = [];
        foreach (Entity::withAreas() as $entity) {
            $roleIds = $this->roleCatalog()->filterValid($this->roleRepo()->getRoles($entity));
            $start = $this->areaRepo()->getStartTarget($entity);
            foreach ($roleIds as $roleId) {
                foreach ($this->areaRepo()->getAllContainers($entity) as $refId) {
                    if (!$this->containerCatalog()->exists($refId)) {
                        continue;
                    }
                    $access = $service->getAccess($roleId, $refId);
                    $title = $this->containerCatalog()->getTitle($refId);
                    $startText = $refId !== $start
                        ? $this->txt('cfg_areas_not_start')
                        : $this->lng($service->isStartingPointSet($roleId, $refId) ? 'yes' : 'no');
                    $rows[] = [
                        'id' => $entity->value . ':' . $roleId . ':' . $refId,
                        'data' => [
                            'entity' => ListTable::text($this->txt($entity->langKey())),
                            'role' => ListTable::text($this->roleCatalog()->getTitle($roleId)),
                            'area' => $this->ui->link()->standard(ListTable::text($title), $this->containerCatalog()->getLink($refId)),
                            'start' => ListTable::text($startText),
                            'visible' => $access['visible'],
                            'read' => $access['read'],
                        ],
                        'sort' => [
                            'entity' => $this->txt($entity->langKey()),
                            'role' => $this->roleCatalog()->getTitle($roleId),
                            'area' => $title,
                            'start' => $startText,
                        ],
                    ];
                }
            }
        }

        if ($rows === []) {
            return $this->info($this->txt('cfg_areas_status_empty'));
        }
        $column = $this->ui->table()->column();
        $html = '<p>' . $this->e($this->txt('cfg_areas_status_info')) . '</p>'
            . (new ListTable('xsa_areas_status', $this->txt('cfg_areas_status'), [
                'entity' => $column->text($this->txt('cfg_entity')),
                'role' => $column->text($this->txt('cfg_role')),
                'area' => $column->link($this->txt('cfg_container')),
                'start' => $column->text($this->txt('cfg_areas_start_set')),
                'visible' => $column->boolean($this->txt('cfg_visible'), $this->lng('yes'), $this->lng('no')),
                'read' => $column->boolean($this->txt('cfg_read'), $this->lng('yes'), $this->lng('no')),
            ], $rows))->render();

        $html .= $this->render(
            $this->ui->button()->primary($this->txt('cfg_areas_apply'), $this->link('confirm'))
        );
        return $html;
    }

    /**
     * Changes "Apply" would make. A start change with ref null sets the
     * dashboard.
     *
     * @return list<array{kind: string, entity: Entity, role: int, ref: ?int, note: string}>
     */
    private function plan(): array
    {
        $service = $this->accessService();
        $changes = [];
        $startAssigned = [];
        foreach (Entity::withAreas() as $entity) {
            $roleIds = $this->roleCatalog()->filterValid($this->roleRepo()->getRoles($entity));
            $mode = $this->areaRepo()->getStartMode($entity);
            $start = $this->areaRepo()->getStartTarget($entity);
            // companies: the start page is set per consultation day (Set up booking)
            $hasStart = $entity !== Entity::COMPANIES && ($mode === EntityAreaRepository::START_DASHBOARD
                || ($start !== null && $this->containerCatalog()->exists($start)));
            if ($mode === EntityAreaRepository::START_DASHBOARD) {
                $start = null;
            }
            foreach ($roleIds as $roleId) {
                if ($hasStart) {
                    if (array_key_exists($roleId, $startAssigned)) {
                        if ($startAssigned[$roleId] !== $start) {
                            $changes[] = ['kind' => 'start_conflict', 'entity' => $entity, 'role' => $roleId, 'ref' => $start, 'note' => ''];
                        }
                    } else {
                        $startAssigned[$roleId] = $start;
                        if (!$service->isStartingPointSet($roleId, $start)) {
                            $current = $service->getStartingPoint($roleId);
                            $note = $current === null ? '' : ($current['type'] === AreaAccessService::START_REPOSITORY_OBJ
                                ? $this->containerCatalog()->getTitle($current['ref_id'])
                                : $this->txt('cfg_areas_other_start'));
                            $changes[] = ['kind' => 'start', 'entity' => $entity, 'role' => $roleId, 'ref' => $start, 'note' => $note];
                        }
                    }
                }
                foreach ($this->areaRepo()->getAllContainers($entity) as $refId) {
                    if ($this->containerCatalog()->exists($refId) && !$service->hasAccess($roleId, $refId)) {
                        $changes[] = ['kind' => 'access', 'entity' => $entity, 'role' => $roleId, 'ref' => $refId, 'note' => ''];
                    }
                }
            }
        }
        // the same role may need access to the same container for several entities
        $unique = [];
        foreach ($changes as $c) {
            $unique[$c['kind'] . ':' . $c['role'] . ':' . ($c['ref'] ?? 0)] ??= $c;
        }
        return array_values($unique);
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
            $text = match ($c['kind']) {
                'start' => $c['note'] === ''
                    ? $this->txt('cfg_areas_change_start')
                    : sprintf($this->txt('cfg_areas_change_start_replace'), $c['note']),
                'start_conflict' => $this->txt('cfg_areas_change_conflict'),
                default => $this->txt('cfg_areas_change_access'),
            };
            $rows[] = [
                'id' => $c['kind'] . ':' . $c['role'] . ':' . ($c['ref'] ?? 0),
                'data' => [
                    'role' => ListTable::text($this->roleCatalog()->getTitle($c['role'])),
                    'area' => ListTable::text($c['ref'] === null
                        ? $this->txt('cfg_areas_start_dashboard')
                        : $this->containerCatalog()->getTitle($c['ref'])),
                    'change' => ListTable::text($text),
                ],
            ];
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_areas_changes', $this->txt('cfg_changes'), [
            'role' => $column->text($this->txt('cfg_role')),
            'area' => $column->text($this->txt('cfg_container')),
            'change' => $column->text($this->txt('cfg_change')),
        ], $rows, max(1, count($rows)));

        $form = $this->ui->input()->container()->form()->standard($this->formAction('apply'), [
            'confirm' => $this->ui->input()->field()->checkbox($this->txt('cfg_apply_confirm'))->withRequired(true),
        ])->withSubmitLabel($this->txt('cfg_areas_apply'));

        return $this->render($this->ui->messageBox()->confirmation($this->txt('cfg_areas_confirm')))
            . $table->render()
            . $this->render($form)
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('show')));
    }

    private function apply(): string
    {
        $form = $this->ui->input()->container()->form()->standard($this->formAction('apply'), [
            'confirm' => $this->ui->input()->field()->checkbox($this->txt('cfg_apply_confirm'))->withRequired(true),
        ]);
        $data = $this->readForm($form);
        if ($data === null || empty($data['confirm'])) {
            $this->redirect('confirm');
        }

        $service = $this->accessService();
        $count = 0;
        foreach ($this->plan() as $c) {
            if ($c['kind'] === 'start') {
                $service->setStartingPoint($c['role'], $c['ref']);
                $count++;
            } elseif ($c['kind'] === 'access') {
                $service->grant($c['role'], $c['ref'], AreaAccessService::ACCESS_OPERATIONS);
                $count++;
            }
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('cfg_applied'), $count), true);
        $this->redirect('show');
    }

    private function areaRepo(): EntityAreaRepository
    {
        return new EntityAreaRepository($this->dic->database());
    }

    private function roleRepo(): EntityRoleRepository
    {
        return new EntityRoleRepository($this->dic->database());
    }

    private function containerCatalog(): ContainerCatalog
    {
        return $this->containers ??= new ContainerCatalog($this->dic->database());
    }

    private function roleCatalog(): RoleCatalog
    {
        return $this->roles ??= new RoleCatalog($this->dic->rbac()->review());
    }

    private function accessService(): AreaAccessService
    {
        return new AreaAccessService($this->dic->database(), $this->dic->rbac()->review(), $this->dic->rbac()->admin());
    }
}
