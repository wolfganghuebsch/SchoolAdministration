<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * Value of the wrong kind (error): digits, a phone number or an e-mail
 * address in a name or company column, letters in a postal code or phone
 * number. Company names may contain short numbers ("Autohaus 2000").
 */
final class WrongTypeRule implements Rule
{
    private const NAMES = [F::TRAINEE_LAST_NAME, F::TRAINEE_FIRST_NAME, F::TRAINER_LAST_NAME, F::TRAINER_FIRST_NAME, F::CLASS_TEACHER];

    public function id(): string
    {
        return 'type';
    }

    public function check(CheckContext $context): iterable
    {
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                $role = $context->roleOf((string) $column);
                if ($role !== null && trim($value) !== '' && $this->isWrong($role, $value)) {
                    yield new Finding($row->sourceId, $row->line, (string) $column, $this->id(), Severity::ERROR, $value);
                }
            }
        }
    }

    public function isWrong(F $role, string $value): bool
    {
        if (in_array($role, self::NAMES, true)) {
            return (bool) preg_match('/\d|@/u', $value);
        }
        return match ($role) {
            // a phone number: at least 6 digits, only separated by spaces, / - + ( )
            F::COMPANY => str_contains($value, '@') || (bool) preg_match('/(?:\d[\s\/\-+()]*){6,}/u', $value),
            // "D-12345" is a known way to write a German postal code
            F::POSTAL_CODE => (bool) preg_match('/\p{L}/u', (string) preg_replace('/^D\s*-?\s*/u', '', trim($value))),
            F::TRAINER_PHONE => (bool) preg_match('/\p{L}/u', (string) preg_replace('/^(tel|fon|telefon)\.?:?\s*/iu', '', trim($value))),
            default => false,
        };
    }
}
