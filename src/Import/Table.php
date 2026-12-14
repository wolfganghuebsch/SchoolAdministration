<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

/**
 * A table read from a data source: header row plus data rows.
 * Every data row has exactly as many cells as the header. $lines holds
 * the line of every data row in the file (row of the sheet, record of the
 * CSV), so that corrections can be written back to the right cell; column
 * i of the table is column i + 1 of the sheet.
 */
final class Table
{
    /**
     * @param list<string>       $header
     * @param list<list<string>> $rows
     * @param list<int>          $lines line in the file per row (empty: row index + 2)
     */
    public function __construct(
        public readonly array $header,
        public readonly array $rows,
        public readonly array $lines = []
    ) {
    }

    /** Line in the file of the row with this index. */
    public function lineOf(int $index): int
    {
        return $this->lines[$index] ?? $index + 2;
    }

    /** @return list<list<string>> */
    public function preview(int $count = 5): array
    {
        return array_slice($this->rows, 0, $count);
    }
}
