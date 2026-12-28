<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Full-time class or part-time vocational school (students with training
 * companies). Blue letters exist only for full-time classes (user decision
 * 2026-12-27). The education programme says it; while it is on "automatic",
 * the students do: most of them have a company = vocational school.
 */
final class FullTime
{
    /** Kinds of an education programme (xsa_abs_school_form.kind). */
    public const AUTO = 0;
    public const FULL_TIME = 1;
    public const VOCATIONAL = 2;

    public static function isFullTime(\ilDBInterface $db, int $objId): bool
    {
        // a demo object shows one example of every module
        if (Demo::isDemo($objId)) {
            return true;
        }
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($objId);
        $kind = $track > 0 ? (new SchoolFormRepository($db))->kind($track) : self::AUTO;
        $students = $kind === self::AUTO ? (new ClassData($db, $objId))->students() : [];
        return self::decide($kind, array_map(static fn(Student $s): bool => $s->get('c_name') !== '', $students));
    }

    /** @param list<bool> $companies per student: has a training company */
    public static function decide(int $kind, array $companies): bool
    {
        return match ($kind) {
            self::FULL_TIME => true,
            self::VOCATIONAL => false,
            default => 2 * count(array_filter($companies)) <= count($companies),
        };
    }
}
