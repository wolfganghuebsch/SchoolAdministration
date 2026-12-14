<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * Incomplete row (error): a row with only a single value, or without
 * company and contact person although the data has such columns. Usually
 * an additional line of the record above (e.g. a second phone number); it
 * would become a letter of its own. One finding for the whole row (at the
 * first filled column); the other findings of the row are dropped.
 */
final class IncompleteRowRule implements Rule
{
    public const ID = 'row';
    private const KEY = [F::COMPANY, F::TRAINER_LAST_NAME, F::TRAINER_FIRST_NAME];

    public function id(): string
    {
        return self::ID;
    }

    public function check(CheckContext $context): iterable
    {
        $keyColumnsChecked = false;
        foreach ($context->rows as $row) {
            foreach (array_keys($row->cells) as $column) {
                if (in_array($context->roleOf((string) $column), self::KEY, true) && $context->isChecked((string) $column)) {
                    $keyColumnsChecked = true;
                    break 2;
                }
            }
        }
        foreach ($context->rows as $row) {
            $filled = [];
            $hasKey = false;
            foreach ($row->cells as $column => $value) {
                if (!$context->isChecked((string) $column) || trim($value) === '') {
                    continue;
                }
                $filled[] = (string) $column;
                $hasKey = $hasKey || in_array($context->roleOf((string) $column), self::KEY, true);
            }
            $checkedCount = count(array_filter(array_keys($row->cells), fn($c) => $context->isChecked((string) $c)));
            $single = count($filled) === 1 && $checkedCount > 2;
            if ($filled !== [] && ($single || ($keyColumnsChecked && !$hasKey))) {
                yield new Finding($row->sourceId, $row->line, $filled[0], $this->id(), Severity::ERROR, $row->cells[$filled[0]]);
            }
        }
    }
}
