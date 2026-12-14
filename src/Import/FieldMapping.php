<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

use SchoolAdministration\Recipients\Trainee;

/**
 * Maps the columns of one data source to field names.
 * Standard fields use their enum value; unmapped columns keep their
 * header text as a free field, so every column can be used in letters.
 */
final class FieldMapping
{
    /** @param array<int, StandardField|null> $columns column index => field */
    public function __construct(private readonly array $columns)
    {
    }

    public static function suggested(Table $table, ?ColumnMatcher $matcher = null): self
    {
        return new self(($matcher ?? new ColumnMatcher())->suggest($table->header));
    }

    /** @return array<int, StandardField|null> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return list<Trainee> */
    public function apply(Table $table, string $sourceLabel): array
    {
        $trainees = [];
        foreach ($table->rows as $rowIndex => $row) {
            $fields = ['source' => $sourceLabel];
            // every column under its name (placeholders use them) and,
            // if it has one, under its internal role (company, class, ...)
            // (values without spaces at the start and end; the plausibility
            // check sees the values as they are in the file)
            foreach ($table->header as $col => $headerName) {
                $fields[$headerName] = trim($row[$col] ?? '');
            }
            foreach ($table->header as $col => $headerName) {
                $field = $this->columns[$col] ?? null;
                if ($field !== null) {
                    $fields[$field->value] = trim($row[$col] ?? '');
                }
            }
            // Row number as in the file
            $trainees[] = new Trainee($sourceLabel, $table->lineOf($rowIndex), $fields);
        }
        return $trainees;
    }
}
