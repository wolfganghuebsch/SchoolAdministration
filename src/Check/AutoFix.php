<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

use SchoolAdministration\Import\StandardField as F;

/**
 * Safe automatic corrections, done without asking (shown in a list, so it
 * stays transparent). Only formal things, never content:
 * - spaces: at the start and end, double, non-breaking, tabs and line
 *   breaks inside a cell become single spaces (all checked columns),
 * - postal code with 4 digits: leading zero added (a German postal code
 *   always has 5 digits; the spreadsheet dropped the zero),
 * - e-mail address: lower case, without spaces at the ends,
 * - phone number: dots, underscores and repeated spaces become single
 *   spaces, only if the digits stay exactly the same.
 * Names, companies and everything else are never changed.
 */
final class AutoFix
{
    public const SPACES = 'spaces';
    public const POSTAL_CODE = 'postal_code';
    public const EMAIL = 'email';
    public const PHONE = 'phone';

    /**
     * @return list<array{sourceId: int, line: int, column: string, before: string, after: string}>
     */
    public function run(CheckContext $context): array
    {
        $fixes = [];
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                $column = (string) $column;
                if (!$context->isChecked($column)) {
                    continue;
                }
                $after = self::fix($context->roleOf($column), $value);
                if ($after !== $value) {
                    $fixes[] = ['sourceId' => $row->sourceId, 'line' => $row->line, 'column' => $column, 'before' => $value, 'after' => $after];
                }
            }
        }
        return $fixes;
    }

    /** Value after all safe corrections for a column with this meaning. */
    public static function fix(?F $role, string $value): string
    {
        $value = self::spaces($value);
        return match ($role) {
            F::POSTAL_CODE => self::postalCode($value),
            F::TRAINER_EMAIL => self::email($value),
            F::TRAINER_PHONE => self::phone($value),
            default => $value,
        };
    }

    public static function spaces(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}\x{200B}]+/u', ' ', $value));
    }

    public static function postalCode(string $value): string
    {
        return preg_match('/^\d{4}$/', $value) ? '0' . $value : $value;
    }

    public static function email(string $value): string
    {
        return str_contains($value, '@') ? mb_strtolower(trim($value)) : $value;
    }

    public static function phone(string $value): string
    {
        $unified = trim((string) preg_replace('/[\s._]+/u', ' ', $value));
        return self::digits($unified) === self::digits($value) ? $unified : $value;
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }
}
