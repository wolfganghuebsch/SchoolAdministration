<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * Phone number with only digits, spaces, "/", "-", "+" and brackets
 * (warning). A number of only digits without leading 0 or + usually lost
 * its 0 in the spreadsheet: suggestion "0" + number. Values with letters
 * are left to WrongTypeRule.
 */
final class PhoneRule implements Rule
{
    public function id(): string
    {
        return 'phone';
    }

    public function check(CheckContext $context): iterable
    {
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                if ($context->roleOf((string) $column) !== F::TRAINER_PHONE || trim($value) === '') {
                    continue;
                }
                $plain = (string) preg_replace('/^(tel|fon|telefon)\.?:?\s*/iu', '', trim($value));
                // a whole number read with decimals ("5754241773.000")
                $plain = (string) preg_replace('/^(\d+)[.,]0+$/', '$1', $plain);
                if (preg_match('/^[1-9]\d{5,13}$/', $plain)) {
                    yield new Finding($row->sourceId, $row->line, (string) $column, $this->id(), Severity::WARNING, $value, '0' . $plain);
                    continue;
                }
                if (preg_match('/\p{L}/u', $plain) || (preg_match('/^[\d\s\/\-+()]+$/', $plain) && preg_match('/\d{3}/', (string) preg_replace('/\D/', '', $plain)))) {
                    continue;
                }
                $fixed = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\d\s\/\-+()]/', ' ', $plain)));
                yield new Finding(
                    $row->sourceId,
                    $row->line,
                    (string) $column,
                    $this->id(),
                    Severity::WARNING,
                    $value,
                    $fixed !== '' && $fixed !== $value && preg_match('/\d{3}/', (string) preg_replace('/\D/', '', $fixed)) ? $fixed : null
                );
            }
        }
    }
}
