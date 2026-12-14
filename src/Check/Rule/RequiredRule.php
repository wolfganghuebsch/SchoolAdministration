<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\CheckRow;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * Empty field. An error only if it breaks a letter: the "one letter per"
 * column, or a field of the address block (company, street, postal code,
 * city) in a row that has a recipient. Other empty fields used by the
 * template are only a hint. If other rows of the same company all have
 * the same value in this column, it is the suggestion (not for the
 * trainee's own data such as name or class).
 */
final class RequiredRule implements Rule
{
    private const ADDRESS = [F::COMPANY, F::STREET, F::POSTAL_CODE, F::CITY];
    private const RECIPIENT = [F::TRAINER_LAST_NAME, F::TRAINER_FIRST_NAME, F::TRAINER_EMAIL];
    /** Data of the trainee: never taken from another row. */
    private const OWN = [F::TRAINEE_LAST_NAME, F::TRAINEE_FIRST_NAME, F::TRAINEE_CLASS, F::TRAINEE_LOGIN];

    public function id(): string
    {
        return 'empty';
    }

    public function check(CheckContext $context): iterable
    {
        $sameCompany = self::companyValues($context);
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                $column = (string) $column;
                $severity = $context->requiredSeverity($column);
                if ($severity === null || trim($value) !== '') {
                    continue;
                }
                if ($severity !== Severity::ERROR) {
                    $severity = in_array($context->roleOf($column), self::ADDRESS, true) && self::hasRecipient($context, $row)
                        ? Severity::ERROR
                        : Severity::WARNING;
                }
                yield new Finding($row->sourceId, $row->line, $column, $this->id(), $severity, $value, self::suggestion($context, $row, $column, $sameCompany));
            }
        }
    }

    /**
     * Values per company and column: company key => column => distinct values.
     *
     * @return array<string, array<string, array<string, true>>>
     */
    private static function companyValues(CheckContext $context): array
    {
        $values = [];
        foreach ($context->rows as $row) {
            $company = self::companyKey($context, $row);
            if ($company === '') {
                continue;
            }
            foreach ($row->cells as $column => $value) {
                if (trim($value) !== '') {
                    $values[$company][(string) $column][trim($value)] = true;
                }
            }
        }
        return $values;
    }

    /** The one value the other rows of the same company have in this column, null if none or several. */
    private static function suggestion(CheckContext $context, CheckRow $row, string $column, array $sameCompany): ?string
    {
        if (in_array($context->roleOf($column), self::OWN, true) || $context->roleOf($column) === F::COMPANY) {
            return null;
        }
        $values = $sameCompany[self::companyKey($context, $row)][$column] ?? [];
        return count($values) === 1 ? (string) array_key_first($values) : null;
    }

    private static function companyKey(CheckContext $context, CheckRow $row): string
    {
        $column = $context->columnWith($row, F::COMPANY);
        return $column === null ? '' : mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $row->cells[$column] ?? '')));
    }

    /** The row gets a letter: a value in the "one letter per" column or a contact person / e-mail. */
    private static function hasRecipient(CheckContext $context, CheckRow $row): bool
    {
        foreach ($row->cells as $column => $value) {
            if (trim($value) === '') {
                continue;
            }
            if ($context->requiredSeverity((string) $column) === Severity::ERROR
                || in_array($context->roleOf((string) $column), self::RECIPIENT, true)) {
                return true;
            }
        }
        return false;
    }
}
