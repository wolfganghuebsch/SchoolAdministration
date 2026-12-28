<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/**
 * A template for a grade query: its columns, the grade scale and how it is
 * filled. Kind "all": every teacher gives one grade per column (e.g. work
 * and social behaviour), the others' grades visible if set, mean per
 * column. Kind "subjects": one column per subject, only its teachers enter,
 * weights and a weighted mean (can be switched off). Owner 0 = template of
 * the administration, else the user's own template.
 */
final class GradeTemplate
{
    /** Former kind "alle bewerten" (one grade per teacher in every column); still shown, no longer offered. */
    public const KIND_ALL = 'all';
    /** "Einschätzung", e.g. Arbeitsverhalten: every teacher of the class gets her own column (user decision 2026-12-16). */
    public const KIND_ASSESS = 'assess';
    public const KIND_SUBJECTS = 'subjects';
    public const KINDS = [self::KIND_ASSESS, self::KIND_SUBJECTS, self::KIND_ALL];
    /** Kinds offered for a new query. */
    public const NEW_KINDS = [self::KIND_ASSESS, self::KIND_SUBJECTS];

    /** @param list<array{0: string, 1: float, 2?: int}> $columns title, weight, teacher (kind "Fächer", 0: none) */
    public function __construct(
        public readonly int $id,
        public int $ownerId,
        public string $title,
        public string $kind = self::KIND_ALL,
        public int $scaleId = 0,
        public array $columns = [],
        public bool $othersVisible = true,
        public bool $mean = true,
        public bool $weighted = false
    ) {
    }

    /** "Mathematik = 2" per line; weight 1 is left out. */
    public function columnLines(): string
    {
        return implode("\n", array_map(
            static fn(array $c): string => $c[1] === 1.0 ? $c[0] : $c[0] . ' = ' . GradeScale::number($c[1]),
            $this->columns
        ));
    }

    /**
     * Columns from the text area: one per line, optional "= weight"
     * (greater than 0, default 1). Errors are the lines with a bad weight.
     *
     * @return array{columns: list<array{0: string, 1: float}>, errors: list<int>}
     */
    public static function parseColumns(string $text): array
    {
        $columns = [];
        $errors = [];
        $seen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $title = $line;
            $weight = 1.0;
            if (str_contains($line, '=')) {
                [$title, $w] = array_map('trim', explode('=', $line, 2));
                $weight = GradeScale::parseNumber($w) ?? -1.0;
            }
            if ($title === '' || $weight <= 0) {
                $errors[] = $i + 1;
                continue;
            }
            $key = mb_strtolower($title);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $columns[] = [$title, $weight];
            }
        }
        return ['columns' => $columns, 'errors' => $errors];
    }

    /**
     * Arithmetic mean of numbers, or weighted with column weights; null
     * without any number. Rounded to one decimal (e.g. 3,2).
     *
     * @param list<array{0: float, 1: float}> $values number, weight
     */
    public static function mean(array $values, bool $weighted): ?float
    {
        $sum = 0.0;
        $weights = 0.0;
        foreach ($values as [$number, $weight]) {
            $w = $weighted ? $weight : 1.0;
            $sum += $number * $w;
            $weights += $w;
        }
        return $weights > 0 ? round($sum / $weights, 1) : null;
    }
}
