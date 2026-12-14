<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

/**
 * The date of a consultation day as stored ("Y-m-d"). Accepts what the
 * form and the database return: a date object, "Y-m-d", "Y-m-d H:i:s",
 * German "d.m.Y" and English "m/d/Y" or "d/m/Y" (user date formats).
 */
final class EventDate
{
    /** "Y-m-d" or null if empty or not a valid date. */
    public static function normalize(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $patterns = [
            '/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/' => [1, 2, 3],
            '/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/' => [3, 2, 1],
            '/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/' => [3, 1, 2],
        ];
        foreach ($patterns as $pattern => [$y, $m, $d]) {
            if (preg_match($pattern, $value, $parts)) {
                [$year, $month, $day] = [(int) $parts[$y], (int) $parts[$m], (int) $parts[$d]];
                if ($y === 3 && $m === 1 && !checkdate($month, $day, $year)) {
                    // "d/m/Y" (British) when "m/d/Y" is no date
                    [$month, $day] = [$day, $month];
                }
                return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
            }
        }
        return null;
    }
}
