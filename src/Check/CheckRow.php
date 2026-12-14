<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

/** One data row as read from the file: source, line of the file, column name => value. */
final class CheckRow
{
    /** @param array<string, string> $cells */
    public function __construct(
        public readonly int $sourceId,
        public readonly int $line,
        public readonly array $cells
    ) {
    }
}
