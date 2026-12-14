<?php

declare(strict_types=1);

namespace SchoolAdministration\Check\Rule;

use SchoolAdministration\Check\CheckContext;
use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Rule;
use SchoolAdministration\Check\Severity;
use SchoolAdministration\Import\StandardField as F;

/**
 * Incomplete contact person (warning): the trainer column holds only
 * "Herr/Frau <name>" or only one word. Only if the data has no separate
 * first name column for the trainer (then one word is normal).
 */
final class IncompleteContactRule implements Rule
{
    private const SALUTATIONS = ['herr', 'herrn', 'frau', 'hr', 'fr', 'dr', 'prof', 'mr', 'mrs', 'ms'];

    public function id(): string
    {
        return 'incomplete';
    }

    public function check(CheckContext $context): iterable
    {
        if ($context->hasRole(F::TRAINER_FIRST_NAME)) {
            return;
        }
        foreach ($context->rows as $row) {
            foreach ($row->cells as $column => $value) {
                if ($context->roleOf((string) $column) === F::TRAINER_LAST_NAME && trim($value) !== '' && self::isIncomplete($value)) {
                    yield new Finding($row->sourceId, $row->line, (string) $column, $this->id(), Severity::WARNING, $value);
                }
            }
        }
    }

    public static function isIncomplete(string $value): bool
    {
        $words = preg_split('/[\s,]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $names = array_filter($words, static fn(string $w) => !in_array(mb_strtolower(rtrim($w, '.')), self::SALUTATIONS, true));
        return count($names) <= 1;
    }
}
