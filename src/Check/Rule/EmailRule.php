<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * E-mail syntax in the column "E-Mail (Versand)" (trainer e-mail role) and
 * in every other column that is not mapped and contains an "@". An error
 * only in the e-mail column and only if the plugin sends mails or creates
 * accounts; otherwise a hint (the letters still work). Suggests the
 * address without spaces and "mailto:" if that is valid.
 */
final class EmailRule implements Rule
{
    public function id(): string
    {
        return 'email';
    }

    public function check(CheckContext $context): iterable
    {
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                $role = $context->roleOf((string) $column);
                $isMail = $role === F::TRAINER_EMAIL || ($role === null && str_contains($value, '@'));
                if (!$isMail || trim($value) === '' || self::isValid($value)) {
                    continue;
                }
                $fixed = self::fix($value);
                $severity = $role === F::TRAINER_EMAIL && $context->mailUsed ? Severity::ERROR : Severity::WARNING;
                yield new Finding($row->sourceId, $row->line, (string) $column, $this->id(), $severity, $value, $fixed);
            }
        }
    }

    public static function isValid(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function fix(string $value): ?string
    {
        $fixed = (string) preg_replace('/\s+/u', '', (string) preg_replace('/^mailto:/i', '', trim($value)));
        $fixed = rtrim($fixed, '.,;');
        return $fixed !== $value && self::isValid($fixed) ? $fixed : null;
    }
}
