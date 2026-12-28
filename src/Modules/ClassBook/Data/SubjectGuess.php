<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The subject an hour probably has, from the same lesson of the weeks before
 * (user message 2026-12-27: remembered for the next week, also when it
 * changes every two weeks). It is only a proposal for an hour nobody has
 * entered yet.
 *
 * Normally the subject of the last time; a single other one after two alike
 * counts as a substitute lesson until it comes again. If the lesson was one subject in
 * even and another one in odd weeks, that of the matching week. Some schools
 * begin the two weeks anew after the holidays; if the lessons since then fit
 * better that way, the weeks before are read the other way round.
 */
final class SubjectGuess
{
    /** Days without any lesson that count as holidays. */
    private const HOLIDAYS = 14;

    /** @var array<string, array<string, string>> weekday/block => day => subject, oldest first */
    private array $slots = [];
    /** @var array<string, array<string, string>> day => block => subject, oldest first */
    private array $days;

    /** @param array<string, array<string, string>> $subjects day "Y-m-d" => block => subject */
    public function __construct(array $subjects)
    {
        ksort($subjects);
        foreach ($subjects as $day => $blocks) {
            $subjects[$day] = array_filter($blocks, static fn(string $s): bool => $s !== '');
            foreach ($subjects[$day] as $block => $subject) {
                $this->slots[self::slot((string) $day, (string) $block)][(string) $day] = $subject;
            }
        }
        $this->days = array_filter($subjects);
    }

    /** Empty if nothing is known about this lesson. */
    public function of(string $day, string $block): string
    {
        $begin = $this->lastBegin($day);
        $guess = $this->guess($day, $block, null);
        if ($guess === '') {
            // days filled in later: the next time after it
            foreach ($this->slots[self::slot($day, $block)] ?? [] as $other => $subject) {
                if ($other > $day) {
                    return $subject;
                }
            }
            return '';
        }
        return $begin !== null && $this->turned($begin, $day) ? $this->guess($day, $block, $begin) : $guess;
    }

    private static function slot(string $day, string $block): string
    {
        return date('N', (int) strtotime($day)) . '/' . $block;
    }

    /** First day of the lessons since the last holidays, null: none before this day. */
    private function lastBegin(string $day): ?string
    {
        $begin = null;
        $previous = null;
        foreach (array_keys($this->days) as $d) {
            $d = (string) $d;
            if ($previous !== null && $d <= $day && $d >= Plan::add($previous, self::HOLIDAYS)) {
                $begin = $d;
            }
            $previous = $d;
        }
        return $begin;
    }

    /** Do the lessons since the holidays, up to the other ones of this day, fit better if the two weeks began anew? */
    private function turned(string $begin, string $before): bool
    {
        $hits = 0;
        foreach ($this->days as $day => $blocks) {
            $day = (string) $day;
            if ($day < $begin || $day > $before) {
                continue;
            }
            foreach ($blocks as $block => $subject) {
                $hits += ($this->guess($day, (string) $block, $begin) === $subject ? 1 : 0) - ($this->guess($day, (string) $block, null) === $subject ? 1 : 0);
            }
        }
        return $hits > 0;
    }

    /** @param string|null $turn days before it count to the other week */
    private function guess(string $day, string $block, ?string $turn): string
    {
        $even = self::isEven($day);
        $same = [];
        $other = [];
        $all = [];
        foreach (array_reverse($this->slots[self::slot($day, $block)] ?? [], true) as $d => $subject) {
            $d = (string) $d;
            if ($d >= $day) {
                continue;
            }
            $all[] = $subject;
            if ((self::isEven($d) !== ($turn !== null && $d < $turn)) === $even) {
                $same[] = $subject;
            } else {
                $other[] = $subject;
            }
        }
        if ($same === [] || $other === [] || $same[0] === $other[0]) {
            return self::usual($all);
        }
        // two weeks only if one of them came twice and the other one did not have it
        $rhythm = (($other[1] ?? null) === $other[0] && ($same[1] ?? null) !== $other[0])
            || (($same[1] ?? null) === $same[0] && ($other[1] ?? null) !== $same[0]);
        if (!$rhythm) {
            return self::usual($all);
        }
        // both weeks well known: a substitute lesson does not count
        return count(array_unique(array_slice($other, 0, 3))) === 1 && count($other) > 2 ? self::usual($same) : $same[0];
    }

    /** The last one; a single other one after two alike was a substitute lesson. @param list<string> $subjects the last one first */
    private static function usual(array $subjects): string
    {
        if ($subjects === []) {
            return '';
        }
        return isset($subjects[2]) && $subjects[1] === $subjects[2] ? $subjects[1] : $subjects[0];
    }

    private static function isEven(string $day): bool
    {
        return (int) date('W', (int) strtotime($day)) % 2 === 0;
    }
}
