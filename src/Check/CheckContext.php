<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

use SchoolAdministration\Import\StandardField;

/**
 * What the rules need: all rows of the entry (all data sources), the meaning of the columns from
 * the field mapping, the required columns (fields of the active letter
 * template, "one letter per" column) and the columns to check at all
 * (only those that matter for the letters).
 */
final class CheckContext
{
    /** @var array<string, StandardField> */
    private array $roles = [];
    /** @var array<string, Severity> */
    private array $required = [];
    /** @var array<string, true>|null */
    private ?array $checked = null;

    /**
     * @param list<CheckRow> $rows
     * @param array<string, StandardField|null> $roles column name => meaning
     * @param array<string, Severity> $required column name => severity if empty
     * @param list<string>|null $checked columns to check (null = all); other columns never get findings
     * @param bool $mailUsed the plugin sends mails or creates accounts: a wrong address in the e-mail column is an error
     */
    public function __construct(public array $rows, array $roles = [], array $required = [], ?array $checked = null, public bool $mailUsed = true)
    {
        if ($checked !== null) {
            $this->checked = [];
            foreach ($checked as $column) {
                $this->checked[self::key((string) $column)] = true;
            }
        }
        foreach ($roles as $column => $role) {
            if ($role !== null) {
                $this->roles[self::key((string) $column)] = $role;
            }
        }
        foreach ($required as $column => $severity) {
            $this->required[self::key((string) $column)] = $severity;
        }
    }

    public function roleOf(string $column): ?StandardField
    {
        return $this->roles[self::key($column)] ?? null;
    }

    public function hasRole(StandardField $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /** Column of a row with the given meaning, null if none. */
    public function columnWith(CheckRow $row, StandardField $role): ?string
    {
        foreach (array_keys($row->cells) as $column) {
            if ($this->roleOf((string) $column) === $role) {
                return (string) $column;
            }
        }
        return null;
    }

    /** Same roles, required and checked columns, other rows. @param list<CheckRow> $rows */
    public function withRows(array $rows): self
    {
        $clone = clone $this;
        $clone->rows = $rows;
        return $clone;
    }

    /**
     * A row without any value in the checked columns (e.g. only a running
     * number, or a spacer row) is not a record: it is skipped.
     */
    public function isEmptyRow(CheckRow $row): bool
    {
        foreach ($row->cells as $column => $value) {
            if ($this->isChecked((string) $column) && trim($value) !== '') {
                return false;
            }
        }
        return true;
    }

    public function isChecked(string $column): bool
    {
        return $this->checked === null || isset($this->checked[self::key($column)]);
    }

    public function requiredSeverity(string $column): ?Severity
    {
        return $this->required[self::key($column)] ?? null;
    }

    private static function key(string $column): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $column)));
    }
}
