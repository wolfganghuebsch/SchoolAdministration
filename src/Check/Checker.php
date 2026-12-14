<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

use SchoolAdministration\Check\Rule\EmailRule;
use SchoolAdministration\Check\Rule\IncompleteContactRule;
use SchoolAdministration\Check\Rule\IncompleteRowRule;
use SchoolAdministration\Check\Rule\PhoneRule;
use SchoolAdministration\Check\Rule\PostalCodeRule;
use SchoolAdministration\Check\Rule\RequiredRule;
use SchoolAdministration\Check\Rule\WrongTypeRule;

/**
 * Rule based plausibility check of imported data (no AI): skips empty rows
 * (no value in the checked columns), runs all rules, at most one finding
 * per cell (the first rule wins, errors first); a row marked as incomplete
 * keeps only that finding.
 */
final class Checker
{
    /** @var list<Rule> */
    private array $rules;

    /** @param list<Rule>|null $rules */
    public function __construct(?array $rules = null)
    {
        $this->rules = $rules ?? [
            new IncompleteRowRule(), new RequiredRule(), new WrongTypeRule(), new EmailRule(), new PostalCodeRule(),
            new PhoneRule(), new IncompleteContactRule(),
        ];
    }

    /** @return list<string> ids of all rules */
    public function ruleIds(): array
    {
        return array_map(static fn(Rule $r) => $r->id(), $this->rules);
    }

    /**
     * Rows that are not records: no value in any checked column.
     *
     * @return list<CheckRow>
     */
    public function emptyRows(CheckContext $context): array
    {
        return array_values(array_filter($context->rows, [$context, 'isEmptyRow']));
    }

    /** @return list<Finding> sorted by source, line and column order */
    public function run(CheckContext $context): array
    {
        $context = $context->withRows(array_values(array_filter($context->rows, fn(CheckRow $r) => !$context->isEmptyRow($r))));
        $order = [];
        foreach ($context->rows as $row) {
            foreach (array_keys($row->cells) as $i => $column) {
                $order[$row->sourceId . '|' . $row->line . '|' . $column] = $i;
            }
        }
        $cells = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->check($context) as $finding) {
                if (!$context->isChecked($finding->column)) {
                    continue;
                }
                $cell = $finding->sourceId . '|' . $finding->line . '|' . $finding->column;
                $known = $cells[$cell] ?? null;
                if ($known === null || ($known->severity === Severity::WARNING && $finding->severity === Severity::ERROR)) {
                    $cells[$cell] = $finding;
                }
            }
        }
        // an incomplete row is one problem, not many
        $rows = [];
        foreach ($cells as $finding) {
            if ($finding->rule === IncompleteRowRule::ID) {
                $rows[$finding->sourceId . '|' . $finding->line] = true;
            }
        }
        $cells = array_filter($cells, static fn(Finding $f) => $f->rule === IncompleteRowRule::ID || !isset($rows[$f->sourceId . '|' . $f->line]));
        $findings = array_values($cells);
        usort($findings, static fn(Finding $a, Finding $b) => [$a->sourceId, $a->line, $order[$a->sourceId . '|' . $a->line . '|' . $a->column] ?? 0]
            <=> [$b->sourceId, $b->line, $order[$b->sourceId . '|' . $b->line . '|' . $b->column] ?? 0]);
        return $findings;
    }
}
