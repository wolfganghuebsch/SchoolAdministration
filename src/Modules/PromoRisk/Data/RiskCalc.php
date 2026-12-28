<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * What the letter says about one student, from the levels entered per
 * subject: the highest level, the crosses and the list of subjects. Pure
 * logic, no database (tested).
 */
final class RiskCalc
{
    /** Key of the student's level among her values (no subject name starts with "@"). */
    public const LEVEL = '@level';
    /** Value of a crossed subject. */
    public const CROSS = 'x';

    /**
     * The level of a code ('' or unknown: none).
     *
     * @param list<RiskLevel> $levels ordered by severity
     */
    public static function levelOf(string $code, array $levels): ?RiskLevel
    {
        $norm = RiskLevel::norm($code);
        if ($norm === '') {
            return null;
        }
        foreach ($levels as $level) {
            if (RiskLevel::norm($level->code) === $norm) {
                return $level;
            }
        }
        return null;
    }

    /**
     * The student's highest level over all subjects (null: no risk, no letter).
     *
     * @param array<string, string> $codes  subject => code
     * @param list<RiskLevel>       $levels ordered by severity
     */
    public static function highest(array $codes, array $levels): ?RiskLevel
    {
        $best = null;
        foreach ($codes as $code) {
            $level = self::levelOf((string) $code, $levels);
            if ($level !== null && ($best === null || $level->position > $best->position)) {
                $best = $level;
            }
        }
        return $best;
    }

    /**
     * Cross field => checked or unchecked symbol: only the highest level is checked.
     *
     * @param list<RiskLevel> $levels
     * @return array<string, string>
     */
    public static function crosses(?RiskLevel $highest, array $levels, string $checked, string $unchecked): array
    {
        $crosses = [];
        foreach ($levels as $level) {
            if ($level->crossField !== '') {
                $crosses[$level->crossField] = $highest !== null && $level->code === $highest->code ? $checked : $unchecked;
            }
        }
        return $crosses;
    }

    /**
     * The crossed subjects joined: "Mathematik, Deutsch und Englisch". The
     * level is in its own field («Gefaehrdungsstufe»), one per student
     * (user decision 2026-12-16).
     *
     * @param list<string>          $subjects in their order
     * @param array<string, string> $codes    the student's values (subject => "x", LEVEL => code)
     * @param list<RiskLevel>       $levels
     * @param string                $and      word before the last subject, e.g. "und"
     */
    public static function subjectsText(array $subjects, array $codes, array $levels, string $and = 'und'): string
    {
        return self::join(self::crossed($codes, $subjects, $levels), $and);
    }

    /**
     * The student's level: the value of the column "Stufe"; for values
     * entered before (a code per subject) the highest of them.
     *
     * @param array<string, string> $codes
     * @param list<string>          $subjects
     * @param list<RiskLevel>       $levels
     */
    public static function studentLevel(array $codes, array $subjects, array $levels): ?RiskLevel
    {
        if (array_key_exists(self::LEVEL, $codes)) {
            return self::levelOf((string) $codes[self::LEVEL], $levels);
        }
        return self::highest(array_intersect_key($codes, array_flip($subjects)), $levels);
    }

    /**
     * The crossed subjects in their order ("x"; before: any code of a level).
     *
     * @param array<string, string> $codes
     * @param list<string>          $subjects
     * @param list<RiskLevel>       $levels
     * @return list<string>
     */
    public static function crossed(array $codes, array $subjects, array $levels): array
    {
        $legacy = !array_key_exists(self::LEVEL, $codes);
        $result = [];
        foreach ($subjects as $subject) {
            $value = (string) ($codes[$subject] ?? '');
            if (self::isCross($value) || ($legacy && self::levelOf($value, $levels) !== null)) {
                $result[] = $subject;
            }
        }
        return $result;
    }

    public static function isCross(string $value): bool
    {
        return RiskLevel::norm($value) === self::CROSS;
    }

    /** @param list<string> $items */
    private static function join(array $items, string $and): string
    {
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }
        $last = array_pop($items);
        $and = trim($and);
        return implode(', ', $items) . ($and !== '' ? ' ' . $and . ' ' : ', ') . $last;
    }
}
