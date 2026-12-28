<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\AreaAccessService;
use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\Settings;

/**
 * Makes the folder for the objects of groups (GroupSetup::SETTING_FOLDER)
 * after the administration has confirmed place and roles (user decision
 * 2026-12-28). Permissions are set only on this new category: "visible" and
 * "read" for the chosen roles, nothing for all others. No existing object is
 * ever changed.
 */
final class ClassFolder
{
    public function __construct(private readonly \ILIAS\DI\Container $dic)
    {
    }

    /**
     * Roles of the administration (General › Roles) who need the folder:
     * staff, and companies and parents for the consultation day.
     *
     * @return array<int, list<Entity>> role id => groups of people with this role
     */
    public function roles(): array
    {
        $repository = new EntityRoleRepository($this->dic->database());
        $roles = [];
        foreach ([Entity::TEACHERS, Entity::MANAGEMENT, Entity::COMPANIES, Entity::PARENTS] as $entity) {
            foreach ($repository->getRoles($entity) as $roleId) {
                // the administrator may do everything anyway
                if ($roleId !== (int) SYSTEM_ROLE_ID && \ilObject::_lookupType($roleId) === 'role') {
                    $roles[$roleId][] = $entity;
                }
            }
        }
        return $roles;
    }

    /** The root of the repository or a category outside the trash. */
    public function isPlace(int $refId): bool
    {
        return $refId === (int) ROOT_FOLDER_ID || (new ContainerCatalog($this->dic->database()))->isCategory($refId);
    }

    /** There is already a category with this name at this place. */
    public function isTaken(int $parentRefId, string $title): bool
    {
        foreach ($this->dic->repositoryTree()->getChildsByType($parentRefId, 'cat') as $child) {
            if (mb_strtolower(trim((string) $child['title'])) === mb_strtolower(trim($title))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<int> $roleIds who may see and open it
     * @return int ref id of the new category
     */
    public function create(int $parentRefId, string $title, array $roleIds): int
    {
        $folder = new \ilObjCategory();
        $folder->setTitle($title);
        $folder->create();
        $folder->createReference();
        $folder->putInTree($parentRefId);
        $refId = (int) $folder->getRefId();
        $rbac = $this->dic->rbac();
        // a new object has no permissions; the role templates of ILIAS are left out on purpose,
        // else e.g. students or visitors without an account could see the folder
        $operations = array_map('intval', \ilRbacReview::_getOperationIdsByName(AreaAccessService::ACCESS_OPERATIONS));
        foreach (array_intersect($roleIds, array_keys($this->roles())) as $roleId) {
            $rbac->admin()->grantPermission($roleId, $operations, $refId);
        }
        (new Settings())->set(GroupSetup::SETTING_FOLDER, (string) $refId);
        return $refId;
    }
}
