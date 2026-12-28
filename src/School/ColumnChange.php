<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * "Ganze Spalte ändern" in Schüler*innen › Tabelle bearbeiten: the new
 * value of one cell for a change of the whole column.
 */
final class ColumnChange
{
    public const ACTIONS = ['clean', 'fill', 'replace'];
    /** Findings of the gap check that only change the format (taken by "clean"). */
    private const FORMAT_RULES = ['decimals', 'phone_zero', 'postal_code', 'email'];

    /**
     * New value of a cell for a change of the whole column, null: unchanged.
     * clean: only the format (spreadsheet decimals, lost leading 0, spaces
     * in e-mail addresses, double spaces); fill: empty cells; replace: cells
     * with exactly that value (case ignored).
     */
    public static function value(string $item, string $action, string $value, string $from, string $to): ?string
    {
        switch ($action) {
            case 'clean':
                $clean = (string) preg_replace('/\s+/u', ' ', trim($value));
                $wrong = $clean === '' ? null : GapCheck::wrong($item, $clean);
                if ($wrong !== null && $wrong[1] !== null && in_array($wrong[0], self::FORMAT_RULES, true)) {
                    $clean = $wrong[1];
                }
                return $clean !== $value ? $clean : null;
            case 'fill':
                return $value === '' && $to !== '' ? $to : null;
            case 'replace':
                return $from !== '' && mb_strtolower($value) === mb_strtolower($from) && $value !== $to ? $to : null;
            default:
                return null;
        }
    }
}
