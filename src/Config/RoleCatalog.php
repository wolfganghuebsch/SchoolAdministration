<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Read access to the global roles of the installation.
 */
final class RoleCatalog
{
    /** @var array<int, string>|null */
    private ?array $roles = null;

    public function __construct(private readonly \ilRbacReview $review)
    {
    }

    /** @return array<int, string> role id => title, sorted by title */
    public function getGlobalRoles(): array
    {
        if ($this->roles === null) {
            $this->roles = [];
            foreach ($this->review->getGlobalRoles() as $roleId) {
                $roleId = (int) $roleId;
                if ($roleId === SYSTEM_ROLE_ID || $roleId === ANONYMOUS_ROLE_ID) {
                    continue;
                }
                $this->roles[$roleId] = \ilObjRole::_getTranslation(\ilObject::_lookupTitle($roleId));
            }
            asort($this->roles, SORT_NATURAL | SORT_FLAG_CASE);
        }
        return $this->roles;
    }

    public function getTitle(int $roleId): string
    {
        return $this->getGlobalRoles()[$roleId] ?? ('#' . $roleId);
    }

    /** @return list<string> */
    public function getLabels(): array
    {
        $labels = [];
        foreach ($this->getGlobalRoles() as $id => $title) {
            $labels[] = LabeledId::encode($title, $id);
        }
        return $labels;
    }

    /**
     * @param list<int> $roleIds
     * @return list<string>
     */
    public function toLabels(array $roleIds): array
    {
        return array_map(fn(int $id) => LabeledId::encode($this->getTitle($id), $id), $roleIds);
    }

    /**
     * Keeps only ids of existing global roles.
     *
     * @param list<int> $roleIds
     * @return list<int>
     */
    public function filterValid(array $roleIds): array
    {
        $roles = $this->getGlobalRoles();
        return array_values(array_filter($roleIds, static fn(int $id) => isset($roles[$id])));
    }
}
