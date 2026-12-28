<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;

/**
 * Booked appointments concerned by a change in step "1. Date": all of them
 * by a new date or other times, else only those of the teams that get other
 * teachers (user decision 2026-12-26: ask only then).
 */
final class BookedChange
{
    /**
     * @param array<int, int> $bookedByTeam team id => booked appointments
     * @param list<int> $teams teams with other teachers
     */
    public static function count(bool $dayChanged, int $booked, array $bookedByTeam, array $teams): int
    {
        return $dayChanged ? $booked : array_sum(array_intersect_key($bookedByTeam, array_flip($teams)));
    }

    public static function otherTeachers(Team $before, Team $after): bool
    {
        $key = static function (Team $t): array {
            $ids = $t->userIds;
            $names = $t->plainNames();
            sort($ids);
            sort($names);
            return [$ids, $names];
        };
        return $key($before) !== $key($after);
    }

    /**
     * Posted values as flat names for hidden fields ("teachers_5[0]"), so a
     * form can be sent again after the question.
     *
     * @return array<string, string>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $name => $value) {
            $key = $prefix === '' ? (string) $name : $prefix . '[' . $name . ']';
            if (is_array($value)) {
                $flat += self::flatten($value, $key);
            } else {
                $flat[$key] = (string) $value;
            }
        }
        return $flat;
    }
}
