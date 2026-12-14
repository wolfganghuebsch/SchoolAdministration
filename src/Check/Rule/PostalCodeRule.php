<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * German postal code with 5 digits (error). Four digits usually mean that
 * the spreadsheet dropped the leading zero: suggestion "0" + value.
 * Values with letters are left to WrongTypeRule.
 */
final class PostalCodeRule implements Rule
{
    public function id(): string
    {
        return 'postal_code';
    }

    public function check(CheckContext $context): iterable
    {
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                if ($context->roleOf((string) $column) !== F::POSTAL_CODE || trim($value) === '' || preg_match('/^\d{5}$/', $value)) {
                    continue;
                }
                $digits = (string) preg_replace('/^D\s*-?\s*/u', '', trim($value));
                if (preg_match('/\p{L}/u', $digits)) {
                    continue;
                }
                $digits = (string) preg_replace('/\D/', '', $digits);
                $suggestion = match (strlen($digits)) {
                    5 => $digits,
                    4 => '0' . $digits,
                    default => null,
                };
                yield new Finding($row->sourceId, $row->line, (string) $column, $this->id(), Severity::ERROR, $value, $suggestion);
            }
        }
    }
}
