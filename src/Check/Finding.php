<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

/**
 * One finding of the plausibility check: a cell (data source, line of the
 * file, column), the rule, the value as it is in the file and, if the
 * rule knows one, a suggestion.
 */
final class Finding
{
    public function __construct(
        public readonly int $sourceId,
        public readonly int $line,
        public readonly string $column,
        public readonly string $rule,
        public readonly Severity $severity,
        public readonly string $original,
        public readonly ?string $suggestion = null
    ) {
    }

    /** Identity across checks: same cell, rule and value (column name without case and extra spaces). */
    public function key(): string
    {
        return self::keyOf($this->sourceId, $this->line, $this->column, $this->rule, $this->original);
    }

    public static function keyOf(int $sourceId, int $line, string $column, string $rule, string $original): string
    {
        return sha1(json_encode([$sourceId, $line, mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $column))), $rule, $original], JSON_UNESCAPED_UNICODE) ?: '');
    }
}
