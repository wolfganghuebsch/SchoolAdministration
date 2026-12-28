<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent;

use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\Modules\Absent\Data\ClassRepository;

/**
 * Who may see a class, on top of "write" on the hub object (RBAC): the role
 * check of the administration (all required roles, or one additional role)
 * AND, once the object's the levels of Verwaltung › Kollegium has Absentismus levels, the
 * central rule (CentralAccess: class teachers of the Kollegium, school
 * management). Before that the old rule: creator or access list;
 * additional roles see all classes if set so.
 */
final class ClassAccess
{
    public function __construct(
        private readonly ClassRepository $classes,
        private readonly \ilRbacReview $review,
        private readonly AbsentSettings $settings = new AbsentSettings(),
        private readonly ?CentralAccess $central = null
    ) {
    }

    private function central(): CentralAccess
    {
        global $DIC;
        return $this->central ?? new CentralAccess($DIC->database());
    }

    public function mayAccess(int $entryId, int $userId): bool
    {
        if (!$this->passesRoles($userId)) {
            return false;
        }
        $central = $this->central()->mayAccess($entryId, $userId);
        if ($central !== null) {
            return $central;
        }
        $class = $this->classes->get($entryId);
        // an entry made before the class pages existed: claimed by the next one who opens it
        if ($class === null || $class->createdBy === $userId || $this->classes->hasAccess($entryId, $userId)) {
            return true;
        }
        return $this->settings->extraSeeAll()
            && array_intersect($this->settings->extraRoles(), $this->roles($userId)) !== [];
    }

    /**
     * Who may add and remove people on the access list: the creator, and
     * the additional roles that see all classes (e.g. school management),
     * so a class never stays without anyone who manages it.
     */
    public function mayManage(int $entryId, int $userId): bool
    {
        if (!$this->mayAccess($entryId, $userId)) {
            return false;
        }
        if ($this->central()->isSetUp($entryId)) {
            // Kollegium: class teachers and the school management may do everything
            return true;
        }
        $class = $this->classes->get($entryId);
        if ($class === null || $class->createdBy === $userId) {
            return true;
        }
        return $this->settings->extraSeeAll()
            && array_intersect($this->settings->extraRoles(), $this->roles($userId)) !== [];
    }

    public function passesRoles(int $userId): bool
    {
        return $this->settings->rolesAllow($this->roles($userId));
    }

    /** @return list<int> */
    private function roles(int $userId): array
    {
        return array_map('intval', $this->review->assignedGlobalRoles($userId));
    }
}
