<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * A "Gefährdungsstufe" of an education programme: the short code typed in
 * the matrix (case does not matter), the name in the letter and the merge
 * field that gets the cross. The position is the severity (higher = worse).
 */
final class RiskLevel
{
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $crossField,
        public readonly int $position = 0
    ) {
    }

    /** Code as compared (trimmed, lower case). */
    public static function norm(string $code): string
    {
        return mb_strtolower(trim($code));
    }

    /**
     * Lines "Kürzel | Name | Kreuzfeld" (the cross field may be left out).
     *
     * @return array{levels: list<RiskLevel>, errors: list<string>} errors: the wrong lines
     */
    public static function parseLines(string $text): array
    {
        $levels = [];
        $errors = [];
        $seen = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $code = $parts[0] ?? '';
            $name = $parts[1] ?? '';
            $norm = self::norm($code);
            if ($code === '' || $name === '' || mb_strlen($code) > 5 || preg_match('/\s/u', $code) === 1 || isset($seen[$norm]) || $norm === 'x') {
                // "x" is the cross of a subject in the matrix, never a level
                $errors[] = trim($line);
                continue;
            }
            $seen[$norm] = true;
            $levels[] = new self($code, mb_substr($name, 0, 100), mb_substr($parts[2] ?? '', 0, 100), count($levels) + 1);
        }
        return ['levels' => $levels, 'errors' => $errors];
    }

    /** @param list<RiskLevel> $levels */
    public static function lines(array $levels): string
    {
        return implode("\n", array_map(
            static fn(RiskLevel $l): string => $l->code . ' | ' . $l->name . ($l->crossField !== '' ? ' | ' . $l->crossField : ''),
            $levels
        ));
    }
}
