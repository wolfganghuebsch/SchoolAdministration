<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * What one student does strikingly often (user message 2026-12-27): leaves
 * after a certain hour although there are more, comes only for a later one,
 * is late for the same hour, misses the same weekday or subject. A pattern
 * needs MIN_TIMES and MIN_SHARE of the occasions; weekday and subject need
 * more, also twice the share of the other ones, else somebody who is often
 * ill would have every pattern. Only counted, never judged: the page shows the numbers.
 */
final class Patterns
{
    public const LEAVES = 'leaves';
    public const COMES = 'comes';
    public const LATE = 'late';
    public const WEEKDAY = 'weekday';
    public const SUBJECT = 'subject';
    public const MIN_TIMES = 3;
    public const MIN_SHARE = 0.15;
    public const MIN_TIMES_COMPARED = 4;
    public const MIN_SHARE_COMPARED = 0.25;

    /**
     * @param iterable<array{day: string, block: string, mark: string, subject?: string}> $marks all marks of one student in closed hours
     * @return list<array{kind: string, what: string, times: int, of: int, unexcused: int}> most frequent first;
     *   "what": the hour, the weekday (1 to 7) or the subject; "unexcused": how many of them are U
     */
    public static function find(iterable $marks): array
    {
        $days = [];
        foreach ($marks as $m) {
            if (Marks::counts($m['mark'])) {
                $days[$m['day']][] = $m;
            }
        }
        $found = [];
        $count = static function (string $kind, string $what, bool $hit, bool $unexcused) use (&$found): void {
            $found[$kind][$what] ??= ['times' => 0, 'of' => 0, 'unexcused' => 0];
            $found[$kind][$what]['of']++;
            $found[$kind][$what]['times'] += $hit ? 1 : 0;
            $found[$kind][$what]['unexcused'] += $hit && $unexcused ? 1 : 0;
        };
        foreach ($days as $day => $hours) {
            usort($hours, static fn(array $a, array $b): int => (int) $a['block'] <=> (int) $b['block']);
            $there = array_keys(array_filter($hours, static fn(array $m): bool => Marks::isPresent($m['mark'])));
            $open = static fn(array $list): bool => in_array(Marks::UNEXCUSED, array_column($list, 'mark'), true);
            $count(self::WEEKDAY, date('N', (int) strtotime((string) $day)), $there === [], $open($hours));
            if ($there === []) {
                continue;
            }
            foreach ($hours as $i => $m) {
                $from = (string) (int) $m['block'];
                if (Marks::isPresent($m['mark']) && $i < count($hours) - 1) {
                    $count(self::LEAVES, (string) self::end($m['block']), $i === max($there), $open(array_slice($hours, $i + 1)));
                }
                if ($i > 0) {
                    $count(self::COMES, $from, $i === min($there), $open(array_slice($hours, 0, $i)));
                }
                if (Marks::isPresent($m['mark'])) {
                    $count(self::LATE, $from, $m['mark'] === Marks::LATE, ($m['excuse'] ?? '') === Marks::UNEXCUSED);
                }
                if (($m['subject'] ?? '') !== '') {
                    $count(self::SUBJECT, $m['subject'], Marks::isAbsent($m['mark']), $m['mark'] === Marks::UNEXCUSED);
                }
            }
        }
        $list = [];
        foreach ($found as $kind => $all) {
            foreach ($all as $what => $n) {
                if ($n['times'] < self::MIN_TIMES || $n['times'] / $n['of'] < self::MIN_SHARE) {
                    continue;
                }
                if ($kind === self::WEEKDAY || $kind === self::SUBJECT) {
                    $times = array_sum(array_column($all, 'times')) - $n['times'];
                    $of = array_sum(array_column($all, 'of')) - $n['of'];
                    if ($n['times'] < self::MIN_TIMES_COMPARED || $n['times'] / $n['of'] < self::MIN_SHARE_COMPARED || $of === 0 || $n['times'] / $n['of'] < 2 * $times / $of) {
                        continue;
                    }
                }
                $list[] = ['kind' => $kind, 'what' => (string) $what] + $n;
            }
        }
        usort($list, static fn(array $a, array $b): int => [$b['times'], $b['times'] / $b['of']] <=> [$a['times'], $a['times'] / $a['of']]);
        return $list;
    }

    /** The last hour of a block: 6 of "5-6". */
    private static function end(string $block): int
    {
        $parts = explode('-', $block);
        return (int) end($parts);
    }
}
