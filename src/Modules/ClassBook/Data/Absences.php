<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The days a student missed, for excusing them later: one line per day,
 * whatever number of blocks was missed. Newest day first.
 *
 * @phpstan-type Mark array{mark: string, minutes: int, note: string, excuse: string}
 */
final class Absences
{
    /**
     * @param array<string, array<string, array<int, Mark>>> $marks day => block => student id => mark
     * @return array<int, array<string, array{blocks: array<string, Mark>, whole: bool, mark: string, late: bool, choice: string, open: bool, note: string}>>
     *   student id => day; "blocks": missed or late, "mark": the same in all blocks missed, else '';
     *   a day only late has no blocks missed: "late", "mark" is V;
     *   "choice": what stands behind E, A, U for the day (F: nothing yet, '': different ones)
     */
    public static function days(array $marks): array
    {
        krsort($marks);
        $list = [];
        foreach ($marks as $day => $blocks) {
            uksort($blocks, static fn(int|string $a, int|string $b): int => (int) $a <=> (int) $b);
            $entered = [];
            $shown = [];
            foreach ($blocks as $block => $students) {
                foreach ($students as $id => $m) {
                    if (Marks::counts($m['mark'])) {
                        $entered[$id] = ($entered[$id] ?? 0) + 1;
                    }
                    if (Marks::isAbsent($m['mark']) || $m['mark'] === Marks::LATE) {
                        $shown[$id][(string) $block] = $m;
                    }
                }
            }
            foreach ($shown as $id => $own) {
                $missed = array_filter($own, static fn(array $m): bool => Marks::isAbsent($m['mark']));
                $kinds = array_values(array_unique(array_column($missed ?: $own, 'mark')));
                $choices = $missed !== [] ? $kinds : array_values(array_unique(array_column($own, 'excuse')));
                $list[$id][(string) $day] = [
                    'blocks' => $own,
                    'whole' => count($missed) === $entered[$id],
                    'mark' => count($kinds) === 1 ? $kinds[0] : '',
                    'late' => $missed === [],
                    'choice' => count($choices) !== 1 ? '' : ($choices[0] !== '' ? $choices[0] : Marks::OPEN),
                    'open' => in_array(Marks::OPEN, $kinds, true),
                    'note' => implode('; ', array_unique(array_filter(array_column($missed ?: $own, 'note'), static fn(string $n): bool => $n !== ''))),
                ];
            }
        }
        return $list;
    }
}
