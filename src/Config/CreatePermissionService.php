<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Who may create and edit School Administration objects, and where.
 *
 * Roles: the roles of the entity "teachers" (if enabled) plus further roles.
 * Containers: the chosen containers (teachers use normal ILIAS, they have
 * no areas of their own).
 * Permissions are only written by apply(), never automatically.
 */
final class CreatePermissionService
{
    public const TYPE = 'xsa';
    /** Operations on School Administration objects for creating roles. */
    public const OBJECT_OPERATIONS = ['visible', 'read', 'write', 'copy', 'delete'];

    public function __construct(
        private readonly Settings $settings,
        private readonly EntityRoleRepository $entityRoles,
        private readonly \ilRbacReview $review,
        private readonly \ilRbacAdmin $admin,
        private readonly \ilTree $tree,
        private readonly AreaAccessService $access
    ) {
    }

    public function includesTeachers(): bool
    {
        return $this->settings->getBool('create_teachers', true);
    }

    /** @return list<int> roles configured in addition to the teachers */
    public function getExtraRoles(): array
    {
        return $this->settings->getIntList('create_roles');
    }

    /** @return list<int> */
    public function getExtraContainers(): array
    {
        return $this->settings->getIntList('create_containers');
    }

    /**
     * @param list<int> $roles
     * @param list<int> $containers
     */
    public function save(bool $teachers, array $roles, array $containers): void
    {
        $this->settings->setBool('create_teachers', $teachers);
        $this->settings->setIntList('create_roles', $roles);
        $this->settings->setIntList('create_containers', $containers);
    }

    /** @return list<int> */
    public function getRoles(): array
    {
        $roles = $this->getExtraRoles();
        if ($this->includesTeachers()) {
            $roles = array_merge($this->entityRoles->getRoles(Entity::TEACHERS), $roles);
        }
        return array_values(array_unique($roles));
    }

    /** @return list<int> */
    public function getContainers(): array
    {
        return array_values(array_unique($this->getExtraContainers()));
    }

    public function canCreate(int $roleId, int $refId): bool
    {
        $ops = array_map('intval', $this->review->getActiveOperationsOfRole($refId, $roleId));
        return in_array(\ilRbacReview::_getOperationIdByName('create_' . self::TYPE), $ops, true);
    }

    /** Folder whose role template applies to new objects created in $refId. */
    public function getTemplateFolder(int $roleId, int $refId): int
    {
        $parents = $this->review->getParentRoleIds($refId);
        return (int) ($parents[$roleId]['parent'] ?? ROLE_FOLDER_ID);
    }

    /** True if new objects in $refId will get all object operations for the role. */
    public function hasTemplate(int $roleId, int $refId): bool
    {
        $have = array_map('intval', $this->review->getOperationsOfRole($roleId, self::TYPE, $this->getTemplateFolder($roleId, $refId)));
        $need = array_map('intval', \ilRbacReview::_getOperationIdsByName(self::OBJECT_OPERATIONS));
        return array_diff($need, $have) === [];
    }

    /** @return list<int> ref ids of existing School Administration objects below $refId */
    public function getObjectsBelow(int $refId): array
    {
        $refs = [];
        foreach ($this->tree->getSubTree($this->tree->getNodeData($refId), false, [self::TYPE]) as $child) {
            $refs[] = (int) $child;
        }
        return $refs;
    }

    /**
     * Changes apply() would make.
     *
     * @param list<int> $validRoles     existing global roles
     * @param list<int> $validContainers existing containers
     * @return list<array{kind: string, role: int, ref: int}>
     */
    public function plan(array $validRoles, array $validContainers): array
    {
        $roles = array_values(array_intersect($this->getRoles(), $validRoles));
        $containers = array_values(array_intersect($this->getContainers(), $validContainers));
        $changes = [];
        $folders = [];
        foreach ($roles as $roleId) {
            foreach ($containers as $refId) {
                if (!$this->canCreate($roleId, $refId)) {
                    $changes[] = ['kind' => 'create', 'role' => $roleId, 'ref' => $refId];
                }
                $folder = $this->getTemplateFolder($roleId, $refId);
                if (!isset($folders[$roleId . ':' . $folder]) && !$this->hasTemplate($roleId, $refId)) {
                    $folders[$roleId . ':' . $folder] = true;
                    $changes[] = ['kind' => 'template', 'role' => $roleId, 'ref' => $folder];
                }
                foreach ($this->getObjectsBelow($refId) as $objRef) {
                    $ops = array_map('intval', $this->review->getActiveOperationsOfRole($objRef, $roleId));
                    $need = array_map('intval', \ilRbacReview::_getOperationIdsByName(self::OBJECT_OPERATIONS));
                    if (array_diff($need, $ops) !== []) {
                        $changes[] = ['kind' => 'object', 'role' => $roleId, 'ref' => $objRef];
                    }
                }
            }
        }
        $unique = [];
        foreach ($changes as $c) {
            $unique[$c['kind'] . ':' . $c['role'] . ':' . $c['ref']] ??= $c;
        }
        return array_values($unique);
    }

    /** @param list<array{kind: string, role: int, ref: int}> $changes */
    public function apply(array $changes): int
    {
        foreach ($changes as $c) {
            match ($c['kind']) {
                'create' => $this->access->grant($c['role'], $c['ref'], ['create_' . self::TYPE]),
                'template' => $this->admin->setRolePermission(
                    $c['role'],
                    self::TYPE,
                    array_map('intval', \ilRbacReview::_getOperationIdsByName(self::OBJECT_OPERATIONS)),
                    $c['ref']
                ),
                'object' => $this->access->grant($c['role'], $c['ref'], self::OBJECT_OPERATIONS),
                default => null,
            };
        }
        return count($changes);
    }
}
