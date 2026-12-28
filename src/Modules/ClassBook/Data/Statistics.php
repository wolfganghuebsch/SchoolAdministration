<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * Counts whole days of one student from the marks of the blocks. A day
 * counts as present if the student was there in every block entered, as
 * "partly" if only in some, else as absent with one mark: F if anything is
 * still open, then U, E, A. Late counts as present; how often and how many
 * minutes is counted per block. Days without an entry
 * and ignored blocks do not count.
 */
final class Statistics
{
    /** Marks of a day missed, in the order of the page */
    public const ABSENT = [Marks::OPEN, Marks::EXCUSED, Marks::CERTIFICATE, Marks::UNEXCUSED];

    private const ORDER = [Marks::OPEN, Marks::UNEXCUSED, Marks::EXCUSED, Marks::CERTIFICATE];

    /**
     * The marks of every student. Only hours closed count.
     *
     * @param array<string, array<string, array<int, array<string, mixed>>>> $marks from BookRepository::marks()
     * @param array<string, array<string, true>> $closed
     * @return array<int, list<array{day: string, block: string, mark: string, minutes: int, excuse: string, subject: string}>> student id => marks
     */
    public static function ofStudents(array $marks, array $closed, array $lessons = []): array
    {
        $list = [];
        foreach ($marks as $day => $blocks) {
            foreach (array_intersect_key($blocks, $closed[$day] ?? []) as $block => $students) {
                foreach ($students as $id => $m) {
                    $list[$id][] = ['day' => (string) $day, 'block' => (string) $block, 'mark' => $m['mark'], 'minutes' => $m['minutes'], 'excuse' => $m['excuse'], 'subject' => $lessons[$day][$block]['subject'] ?? ''];
                }
            }
        }
        return $list;
    }

    /** One day: '' nothing entered, 'x' present, 'partly', else the mark of the absence. */
    public static function day(array $marks): string
    {
        $marks = array_values(array_filter($marks, Marks::counts(...)));
        if ($marks === []) {
            return '';
        }
        $absent = array_values(array_filter($marks, Marks::isAbsent(...)));
        if ($absent === []) {
            return Marks::PRESENT;
        }
        if (count($absent) < count($marks)) {
            return 'partly';
        }
        foreach (self::ORDER as $mark) {
            if (in_array($mark, $absent, true)) {
                return $mark;
            }
        }
        return Marks::OPEN;
    }

    /**
     * @param iterable<array{day: string, mark: string, minutes: int, excuse?: string}> $marks all marks of one student
     * @return array<string, int> x, partly, F, E, A, U (days), V (times), VE (times late and excused), minutes
     */
    public static function count(iterable $marks): array
    {
        $result = ['x' => 0, 'partly' => 0, 'F' => 0, 'E' => 0, 'A' => 0, 'U' => 0, 'V' => 0, 'VE' => 0, 'minutes' => 0];
        $days = [];
        foreach ($marks as $m) {
            $days[$m['day']][] = $m['mark'];
            if ($m['mark'] === Marks::LATE) {
                $result['V']++;
                $result['VE'] += self::isExcused($m) ? 1 : 0;
                $result['minutes'] += $m['minutes'];
            }
        }
        foreach ($days as $day) {
            $kind = self::day($day);
            if ($kind !== '') {
                $result[$kind]++;
            }
        }
        return $result;
    }

    /**
     * The days behind the numbers of count().
     *
     * @param iterable<array{day: string, mark: string, minutes: int, excuse?: string}> $marks all marks of one student
     * @return array<string, list<string>> x, partly, F, E, A, U, V, VE and VU (late, excused and unexcused) => days, oldest first
     */
    public static function dates(iterable $marks): array
    {
        $result = ['x' => [], 'partly' => [], 'F' => [], 'E' => [], 'A' => [], 'U' => [], 'V' => [], 'VE' => [], 'VU' => []];
        $late = [];
        $days = [];
        foreach ($marks as $m) {
            $days[$m['day']][] = $m['mark'];
            if ($m['mark'] === Marks::LATE) {
                $late['V'][$m['day']] = true;
                if (self::isExcused($m)) {
                    $late['VE'][$m['day']] = true;
                } elseif (($m['excuse'] ?? '') === Marks::UNEXCUSED) {
                    $late['VU'][$m['day']] = true;
                }
            }
        }
        ksort($days);
        foreach ($days as $day => $own) {
            $kind = self::day($own);
            if (isset($result[$kind])) {
                $result[$kind][] = (string) $day;
            }
        }
        foreach ($late as $kind => $own) {
            ksort($own);
            $result[$kind] = array_map('strval', array_keys($own));
        }
        return $result;
    }

    /**
     * The minutes of every late arrival of a day in brackets, first lesson
     * first: "(12)", "(12+5)" (user message 2026-12-27, "also 18.08.27(12)").
     *
     * @param iterable<array{day: string, block?: string, mark: string, minutes: int, excuse?: string}> $marks all marks of one student
     * @param 'V'|'VE'|'VU' $kind as in dates()
     * @return array<string, string> day => brackets; without minutes entered the day is missing
     */
    public static function minutesOfDays(iterable $marks, string $kind): array
    {
        $days = [];
        foreach ($marks as $m) {
            $fits = match ($kind) {
                'VE' => self::isExcused($m),
                'VU' => ($m['excuse'] ?? '') === Marks::UNEXCUSED,
                default => true,
            };
            if ($m['mark'] === Marks::LATE && $m['minutes'] > 0 && $fits) {
                $days[$m['day']][$m['block'] ?? ''] = $m['minutes'];
            }
        }
        return array_map(static function (array $blocks): string {
            uksort($blocks, static fn(int|string $a, int|string $b): int => strnatcmp((string) $a, (string) $b));
            return '(' . implode('+', $blocks) . ')';
        }, $days);
    }

    /** A late arrival with an excuse or a certificate. @param array{excuse?: string} $m */
    private static function isExcused(array $m): bool
    {
        return in_array($m['excuse'] ?? '', [Marks::EXCUSED, Marks::CERTIFICATE], true);
    }

    /** Whole days missed, whatever the reason. @param array<string, int> $counts from count() */
    public static function absent(array $counts): int
    {
        return array_sum(array_intersect_key($counts, array_flip(self::ABSENT)));
    }
}
