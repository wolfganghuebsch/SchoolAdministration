<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Modules\Grades\Data\GradeQuery;

/**
 * Who may do what in a grade query (on top of "write" on the object):
 * the creator and the school management set it up and see everything;
 * invited teachers enter grades (in kind "Fächer" only in their columns)
 * and see the overview if "others visible" is on.
 */
final class GradeAccess
{
    /** @param array<int, list<int>> $members usr id => column ids */
    public function __construct(
        private readonly GradeQuery $query,
        private readonly array $members,
        private readonly bool $management
    ) {
    }

    public function isOwner(int $userId): bool
    {
        return $this->management || ($this->query->createdBy > 0 && $this->query->createdBy === $userId);
    }

    public function isMember(int $userId): bool
    {
        return isset($this->members[$userId]);
    }

    public function mayAccess(int $userId): bool
    {
        return $this->isOwner($userId) || $this->isMember($userId);
    }

    public function mayOverview(int $userId): bool
    {
        return $this->isOwner($userId) || ($this->isMember($userId) && $this->query->othersVisible);
    }

    /**
     * Columns the person enters grades in (user decision 2026-12-16): every
     * teacher only her own ("Fächer": her subjects, "Einschätzung": her own
     * column; former kind "all": her own grade in every column); only the
     * class teachers and the school management enter in every column.
     *
     * @return list<int>
     */
    public function editableColumns(int $userId): array
    {
        $all = array_map(static fn(array $c): int => $c['id'], $this->query->columns);
        if ($this->management) {
            return $all;
        }
        if (!$this->isMember($userId)) {
            return [];
        }
        if ($this->query->gradesPerTeacher()) {
            return $all;
        }
        return array_values(array_intersect($all, $this->members[$userId]));
    }

    /** Teacher of a grade: the person in the former kind "all", else 0 (one grade per cell). */
    public function valueUser(int $userId): int
    {
        return $this->query->gradesPerTeacher() ? $userId : 0;
    }

    /** Sees the grades of the other columns while entering (creator always, else "Noten der anderen sichtbar"). */
    public function seesOthers(int $userId): bool
    {
        return $this->isOwner($userId) || $this->query->othersVisible;
    }
}
