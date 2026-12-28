<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/**
 * A grade scale of the administration (e.g. "Schulnoten", "Punkte"): the
 * grades a teacher may enter, each with the number used for the mean.
 * Written by hand one grade per line: "2-" with "= 2,3", or just "11".
 */
final class GradeScale
{
    /** @param list<array{0: string, 1: float}> $grades label, number */
    public function __construct(
        public readonly int $id,
        public string $title,
        public array $grades
    ) {
    }

    /** "1+ = 0,7" per line; a number alone is its own value. */
    public function toLines(): string
    {
        return implode("\n", array_map(
            static fn(array $g): string => is_numeric(str_replace(',', '.', $g[0])) && (float) str_replace(',', '.', $g[0]) === $g[1]
                ? $g[0]
                : $g[0] . ' = ' . self::number($g[1]),
            $this->grades
        ));
    }

    /** "2,3" (German decimal comma, no trailing zeros). */
    public static function number(float $value): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }

    /** "2,3" or "2.3" => 2.3; null if it is no number. */
    public static function parseNumber(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));
        return $value !== '' && is_numeric($value) ? (float) $value : null;
    }

    /**
     * Grades from the text area. Errors are the lines (1-based) without a
     * number; duplicate labels count once.
     *
     * @return array{grades: list<array{0: string, 1: float}>, errors: list<int>}
     */
    public static function parseLines(string $text): array
    {
        $grades = [];
        $errors = [];
        $seen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$label, $number] = str_contains($line, '=')
                ? array_map('trim', explode('=', $line, 2))
                : [$line, $line];
            $value = self::parseNumber($number);
            if ($label === '' || $value === null) {
                $errors[] = $i + 1;
                continue;
            }
            if (!isset($seen[$label])) {
                $seen[$label] = true;
                $grades[] = [$label, $value];
            }
        }
        return ['grades' => $grades, 'errors' => $errors];
    }
}
