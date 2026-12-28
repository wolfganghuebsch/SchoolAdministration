<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;

/**
 * What a person may do in a School Administration object, from its
 * Kollegium (user decision 2026-12-16; one object = one class):
 * class teachers and the school management may do everything, the other
 * teachers of the Kollegium only a little (each module says what). While
 * the Kollegium is empty the old rule applies ("write" through the ILIAS
 * role is enough). Always on top of "write", never instead of it.
 */
final class Staff
{
    /** @var array<int, array<int, array{usr_id: int, class_teacher: bool}>> */
    private static array $cache = [];

    /** @return array<int, array{usr_id: int, class_teacher: bool}> */
    private static function teachers(int $objId): array
    {
        if (!isset(self::$cache[$objId])) {
            global $DIC;
            self::$cache[$objId] = (new TeacherRepository($DIC->database(), $objId))->all();
        }
        return self::$cache[$objId];
    }

    /**
     * Somebody is in the Kollegium: the rules below apply. They always
     * apply to an object of an ILIAS group, also if the group is empty, gone
     * or disconnected.
     */
    public static function isSetUp(int $objId): bool
    {
        return self::teachers($objId) !== [] || self::isRestricted($objId);
    }

    /** Ref id of the ILIAS group or course the object belongs to, 0: none. */
    public static function groupOf(int $objId): int
    {
        global $DIC;
        return (new GroupLink($DIC->database()))->groupOf($objId);
    }

    /** Belongs to an ILIAS group or did (Hub\GroupLink). */
    public static function isRestricted(int $objId): bool
    {
        global $DIC;
        return (new GroupLink($DIC->database()))->isRestricted($objId);
    }

    /**
     * Sees the object like a teacher of the class: the Kollegium and, in an
     * object of an ILIAS group, everybody with the teacher role who may read
     * the group (user decision 2026-12-26). Only the Kollegium gets mails.
     */
    public static function isTeacher(int $objId, int $userId): bool
    {
        if (isset(self::teachers($objId)[$userId])) {
            return true;
        }
        $group = self::groupOf($objId);
        return $group > 0 && GroupStaff::mayVisit($group, $userId);
    }

    public static function isClassTeacher(int $objId, int $userId): bool
    {
        return (self::teachers($objId)[$userId]['class_teacher'] ?? false) === true;
    }

    /** Everything: class teacher, school management, or the Kollegium is still empty. */
    public static function mayDoAll(int $objId, int $refId, int $userId): bool
    {
        return !self::isSetUp($objId) || self::isClassTeacher($objId, $userId) || SchoolAccess::mayManage($refId, $userId);
    }

    /** Class teacher or school management (also while the Kollegium is empty: only these). */
    public static function isLead(int $objId, int $refId, int $userId): bool
    {
        return self::isClassTeacher($objId, $userId) || SchoolAccess::mayManage($refId, $userId);
    }

    /** @return list<int> user ids of the class teachers of the Kollegium */
    public static function classTeachers(int $objId): array
    {
        return array_values(array_map(
            static fn(array $t): int => $t['usr_id'],
            array_filter(self::teachers($objId), static fn(array $t): bool => $t['class_teacher'])
        ));
    }

    /** After a change of the Kollegium. */
    public static function forget(int $objId): void
    {
        unset(self::$cache[$objId]);
        TeacherRepository::forget();
    }
}
