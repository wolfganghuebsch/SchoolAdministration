<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Reads CSV, XLSX, XLS and ODS files into a Table.
 * Everything happens locally on the server; no data leaves it.
 */
final class TableReader
{
    public const CSV_DELIMITERS = [';', ',', "\t", '|'];

    /**
     * @param string      $path      file on disk
     * @param string      $extension original file extension (uploads often have temp names)
     * @param string|null $sheet     worksheet name for spreadsheets, null = first sheet
     * @param string|null $delimiter CSV delimiter, null = detect
     */
    public function read(string $path, string $extension, ?string $sheet = null, ?string $delimiter = null): Table
    {
        $extension = strtolower(ltrim($extension, '.'));
        if ($extension === 'csv' || $extension === 'txt') {
            return $this->readCsv((string) file_get_contents($path), $delimiter);
        }
        if (in_array($extension, ['xlsx', 'xls', 'ods'], true)) {
            return $this->readSpreadsheet($path, $extension, $sheet);
        }
        throw new \InvalidArgumentException('Unsupported file type: ' . $extension);
    }

    /** @return list<string> worksheet names of a spreadsheet file */
    public function listSheets(string $path, string $extension): array
    {
        return $this->createReader(strtolower($extension))->listWorksheetNames($path);
    }

    public function readCsv(string $content, ?string $delimiter = null): Table
    {
        $content = $this->toUtf8($content);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $delimiter ??= $this->detectDelimiter($content);

        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $lines = [];
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $lines[] = array_map(static fn($c) => (string) $c, $cells);
        }
        fclose($handle);

        return $this->toTable($lines);
    }

    public function detectDelimiter(string $content): string
    {
        $firstLine = strtok($content, "\n") ?: '';
        $best = ';';
        $bestCount = 0;
        foreach (self::CSV_DELIMITERS as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }
        return $best;
    }

    private function toUtf8(string $content): string
    {
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }
        // Typical export of German school software on Windows
        return mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    /**
     * Reads the values as shown in the spreadsheet. Styles are loaded too,
     * because only then the reader knows merged cells (a company or trainer
     * written once for several trainees) and number formats (postal codes
     * with leading zeros). Merged cells get the value of their first cell.
     * Formulas are calculated; if that fails, the value Excel saved is used.
     */
    private function readSpreadsheet(string $path, string $extension, ?string $sheet): Table
    {
        $reader = $this->createReader($extension);
        $reader->setReadDataOnly(false);
        $reader->setReadEmptyCells(false);
        $book = $reader->load($path);
        $ws = $sheet !== null ? $book->getSheetByName($sheet) : $book->getSheet(0);
        if ($ws === null) {
            throw new \InvalidArgumentException('Worksheet not found: ' . $sheet);
        }
        $lastRow = $ws->getHighestDataRow();
        $lastCol = Coordinate::columnIndexFromString($ws->getHighestDataColumn());
        $lines = [];
        for ($row = 1; $row <= $lastRow; $row++) {
            $line = [];
            for ($col = 1; $col <= $lastCol; $col++) {
                $line[] = $ws->cellExists([$col, $row]) ? self::cellText($ws->getCell([$col, $row])) : '';
            }
            $lines[] = $line;
        }
        foreach ($ws->getMergeCells() as $range) {
            [$from, $to] = Coordinate::rangeBoundaries($range);
            $value = $lines[$from[1] - 1][$from[0] - 1] ?? '';
            for ($row = $from[1]; $row <= min($to[1], $lastRow); $row++) {
                for ($col = $from[0]; $col <= min($to[0], $lastCol); $col++) {
                    $lines[$row - 1][$col - 1] = $value;
                }
            }
        }
        $book->disconnectWorksheets();

        return $this->toTable($lines);
    }

    /**
     * Text of a cell as shown in the spreadsheet. Whole numbers never get
     * decimals ("3023125001", not "3023125001.000"), unless the format
     * adds leading zeros (postal codes "01234"); dates and other numbers
     * keep their display format.
     */
    public static function cellText(Cell $cell): string
    {
        try {
            $value = (string) $cell->getFormattedValue();
        } catch (\Throwable) {
            $value = (string) $cell->getOldCalculatedValue();
        }
        if ($cell->isFormula() && ($value === '' || str_starts_with($value, '#'))) {
            $value = (string) $cell->getOldCalculatedValue();
        }
        $raw = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        if ((is_int($raw) || is_float($raw)) && !Date::isDateTime($cell)) {
            return self::numberText($raw, $value);
        }
        // "15/08/2008" (day first) could later be mistaken for the "8/15/2008" of Excel's usual date format
        if (preg_match('#^\d{1,2}/\d{1,2}/\d{2,4}$#', $value) === 1 && (is_int($raw) || is_float($raw))
            && preg_match('#^(\[[^\]]*\])*d#i', $cell->getStyle()->getNumberFormat()->getFormatCode() ?? '') === 1) {
            return Date::excelToDateTimeObject($raw)->format('d.m.Y');
        }
        return $value;
    }

    /** Display text of a number: whole numbers without decimals and thousands separators, leading zeros of the format kept. */
    public static function numberText(int|float $number, string $formatted): string
    {
        // only plain number displays (no %, currency, text in the format)
        if (is_float($number) && (floor($number) !== $number || abs($number) >= 1e15)
            || !preg_match("/^-?[\\d.,' \\x{00A0}]+$/u", trim($formatted))) {
            return $formatted;
        }
        $integer = (string) (int) $number;
        $digits = trim($formatted);
        // the format shows leading zeros, e.g. "00000" for postal codes
        if (preg_match('/^0\d+$/', $digits) && ltrim($digits, '0') === ltrim($integer, '0')) {
            return $digits;
        }
        return $integer;
    }

    private function createReader(string $extension): IReader
    {
        return IOFactory::createReader(match ($extension) {
            'xlsx' => 'Xlsx',
            'xls' => 'Xls',
            'ods' => 'Ods',
            default => throw new \InvalidArgumentException('Unsupported file type: ' . $extension),
        });
    }

    /** @param list<list<string>> $lines */
    private function toTable(array $lines): Table
    {
        // Skip empty lines before the header; remember the line numbers (1-based)
        $number = 1;
        while ($lines !== [] && $this->isEmpty($lines[0])) {
            array_shift($lines);
            $number++;
        }
        if ($lines === []) {
            return new Table([], []);
        }

        $header = array_map('trim', array_shift($lines));
        // Drop trailing empty header cells
        while ($header !== [] && end($header) === '') {
            array_pop($header);
        }
        foreach ($header as $i => $name) {
            if ($name === '') {
                $header[$i] = 'Column ' . ($i + 1);
            }
        }
        $width = count($header);

        $rows = [];
        $numbers = [];
        foreach ($lines as $i => $line) {
            if ($this->isEmpty($line)) {
                continue;
            }
            // values as in the file (spaces are found by the plausibility check)
            $line = array_slice(array_pad($line, $width, ''), 0, $width);
            $rows[] = $line;
            $numbers[] = $number + 1 + $i;
        }

        return new Table(array_values($header), $rows, $numbers);
    }

    /** @param list<string> $line */
    private function isEmpty(array $line): bool
    {
        return implode('', array_map('trim', $line)) === '';
    }
}
