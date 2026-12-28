<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\School\ClassListRepository;

/**
 * The active students of a conference with their row of the class master
 * data, and how many of their letters are not marked as sent.
 */
final class ConferenceStudents
{
    /** @return array<int, array{pr: array, student: Student}> by student id */
    public static function load(\ilDBInterface $db, int $objId, int $entryId): array
    {
        $lists = new ClassListRepository($db, $objId);
        $class = $lists->ownClass();
        $rows = [];
        $header = [];
        if ($class !== null) {
            foreach ($lists->students($class['id']) as $s) {
                $rows[$s['key']] = $s['data'];
                foreach (array_keys($s['data']) as $column) {
                    $header[(string) $column] = true;
                }
            }
        }
        $header = array_keys($header);
        $profile = $class !== null ? (new ExportProfileRepository($db))->get($class['profile_id']) : null;
        $map = $profile !== null ? $profile->mapFor($header) : ImportProfile::map($header);
        $list = [];
        foreach ((new PrRepository($db))->students($entryId) as $pr) {
            $list[$pr['id']] = [
                'pr' => $pr,
                'student' => new Student($pr['id'], $pr['key'], $rows[$pr['key']] ?? [], $map, true, $pr['adult']),
            ];
        }
        return $list;
    }

    /**
     * Letters not sent yet: a group is marked as a whole, so only what was
     * added since its last mark is open.
     *
     * @param list<?string>                             $groups group of each student with a level (null: age not known yet)
     * @param list<array{group: string, letters: int}> $sent   marks, newest first
     */
    public static function unsent(array $groups, array $sent): int
    {
        $newest = [];
        foreach ($sent as $s) {
            $newest[$s['group']] ??= $s['letters'];
        }
        $open = count(array_filter($groups, static fn(?string $g): bool => $g === null));
        foreach (array_count_values(array_filter($groups, static fn(?string $g): bool => $g !== null)) as $group => $count) {
            $open += max(0, $count - ($newest[$group] ?? 0));
        }
        return $open;
    }
}
