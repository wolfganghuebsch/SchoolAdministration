<?php

declare(strict_types=1);

namespace SchoolAdministration\Recipients;

final class Trainee
{
    /** @param array<string, string> $fields all mapped fields of the source row */
    public function __construct(
        public readonly string $sourceLabel,
        public readonly int $rowNumber,
        public readonly array $fields
    ) {
    }

    public function get(string $field): string
    {
        return $this->fields[$field] ?? '';
    }
}
