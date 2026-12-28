<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\School\Staff;

/**
 * Absentismus access by Verwaltung › Kollegium (user decision 2026-12-16;
 * one object = one class): its class teachers and the school management
 * see the classes of the object, the other teachers never. While the
 * Kollegium is empty, the old rule (creator and access list of the class)
 * applies.
 */
final class CentralAccess
{
    /** @var array<int, array{obj: int, ref: int, title: string}|null> */
    private static array $entries = [];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array{obj: int, ref: int, title: string}|null */
    private function entry(int $entryId): ?array
    {
        if (!array_key_exists($entryId, self::$entries)) {
            $repo = new EntryRepository($this->db);
            $objId = $repo->objIdOf($entryId);
            $entry = $objId > 0 ? $repo->get($entryId, $objId) : null;
            $refId = 0;
            foreach ($objId > 0 ? \ilObject::_getAllReferences($objId) : [] as $ref) {
                if (!\ilObject::_isInTrash((int) $ref)) {
                    $refId = (int) $ref;
                    break;
                }
            }
            self::$entries[$entryId] = $entry !== null && $refId > 0 ? ['obj' => $objId, 'ref' => $refId, 'title' => $entry->title] : null;
        }
        return self::$entries[$entryId];
    }

    /** Somebody is in the Kollegium of the object (one object = one class). */
    public function isSetUp(int $entryId): bool
    {
        $entry = $this->entry($entryId);
        return $entry !== null && Staff::isSetUp($entry['obj']);
    }

    public function isManagement(int $entryId, int $userId): bool
    {
        $entry = $this->entry($entryId);
        return $entry !== null && SchoolAccess::mayManage($entry['ref'], $userId);
    }

    /**
     * May the person see the class? Class teachers and the school
     * management; other teachers of the Kollegium never (sensitive data).
     * null: the Kollegium is empty (the old rule applies).
     */
    public function mayAccess(int $entryId, int $userId): ?bool
    {
        if (!$this->isSetUp($entryId)) {
            return null;
        }
        $entry = $this->entry($entryId);
        return Staff::isLead($entry['obj'], $entry['ref'], $userId);
    }

    /** @return list<int> the class teachers of the object (Kollegium) */
    public function classTeachers(int $entryId): array
    {
        $entry = $this->entry($entryId);
        return $entry === null ? [] : (new TeacherRepository($this->db, $entry['obj']))->classTeachers();
    }

    /** @param list<string> $classes */
    public static function teaches(array $classes, string $class): bool
    {
        $class = mb_strtolower(trim($class));
        foreach ($classes as $c) {
            if ($class !== '' && mb_strtolower(trim($c)) === $class) {
                return true;
            }
        }
        return false;
    }
}
