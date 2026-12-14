<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Writes corrected values back into a copy of the original file: same
 * sheet, same column order, formatting kept as far as PhpSpreadsheet can
 * (merged cells get the value in their first cell). CSV files keep their
 * delimiter, encoding and line ends. For uploaded files, which are not
 * stored, a new XLSX is built from the table.
 */
final class CorrectedFileWriter
{
    /**
     * @param array<int, array<int, string>> $cells line of the file => column index (0-based) => new value
     */
    public function spreadsheet(string $bytes, string $extension, ?string $sheet, array $cells): string
    {
        $extension = strtolower($extension);
        $type = match ($extension) {
            'xlsx' => 'Xlsx',
            'xls' => 'Xls',
            'ods' => 'Ods',
            default => throw new \InvalidArgumentException('Unsupported file type: ' . $extension),
        };
        $in = $this->temp($bytes, $extension);
        $out = $this->temp('', $extension);
        try {
            $reader = IOFactory::createReader($type);
            $reader->setReadDataOnly(false);
            $book = $reader->load($in);
            $ws = $sheet !== null && $sheet !== '' ? $book->getSheetByName($sheet) : $book->getSheet(0);
            if ($ws === null) {
                throw new \InvalidArgumentException('Worksheet not found: ' . $sheet);
            }
            $merged = array_map(static fn(string $r) => Coordinate::rangeBoundaries($r), array_values($ws->getMergeCells()));
            foreach ($cells as $line => $columns) {
                foreach ($columns as $index => $value) {
                    [$col, $row] = [$index + 1, (int) $line];
                    foreach ($merged as [$from, $to]) {
                        if ($col >= $from[0] && $col <= $to[0] && $row >= $from[1] && $row <= $to[1]) {
                            [$col, $row] = [$from[0], $from[1]];
                            break;
                        }
                    }
                    self::setValue($ws->getCell([$col, $row]), (string) $value);
                }
            }
            $writer = IOFactory::createWriter($book, $type);
            if (method_exists($writer, 'setPreCalculateFormulas')) {
                $writer->setPreCalculateFormulas(false);
            }
            $writer->save($out);
            $book->disconnectWorksheets();
            return (string) file_get_contents($out);
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    /** @param array<int, array<int, string>> $cells record number (1-based) => column index => new value */
    public function csv(string $bytes, ?string $delimiter, array $cells): string
    {
        $bom = str_starts_with($bytes, "\xEF\xBB\xBF");
        $utf8 = mb_check_encoding($bytes, 'UTF-8');
        $content = $utf8 ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $delimiter ??= (new TableReader())->detectDelimiter($content);

        $in = fopen('php://memory', 'r+');
        fwrite($in, $content);
        rewind($in);
        $out = fopen('php://memory', 'r+');
        $number = 0;
        while (($record = fgetcsv($in, null, $delimiter, '"', '')) !== false) {
            $number++;
            if ($record === [null]) {
                fwrite($out, $eol);
                continue;
            }
            foreach ($cells[$number] ?? [] as $index => $value) {
                $record = array_pad($record, $index + 1, '');
                $record[$index] = $value;
            }
            fputcsv($out, array_map(static fn($v) => (string) $v, $record), $delimiter, '"', '', $eol);
        }
        rewind($out);
        $result = (string) stream_get_contents($out);
        fclose($in);
        fclose($out);
        if (!$utf8) {
            $result = mb_convert_encoding($result, 'Windows-1252', 'UTF-8');
        }
        return ($bom ? "\xEF\xBB\xBF" : '') . $result;
    }

    /** A new XLSX with the header and all rows of the table (as text). */
    public function fromTable(Table $table): string
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet();
        foreach ([$table->header, ...$table->rows] as $r => $values) {
            foreach (array_values($values) as $c => $value) {
                $ws->getCell([$c + 1, $r + 1])->setValueExplicit((string) $value, DataType::TYPE_STRING);
            }
        }
        $out = $this->temp('', 'xlsx');
        try {
            IOFactory::createWriter($book, 'Xlsx')->save($out);
            $book->disconnectWorksheets();
            return (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }
    }

    /** Numbers stay numbers (unless they have a leading zero, like postal codes), everything else is text. */
    private static function setValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, string $value): void
    {
        if (preg_match('/^-?[1-9]\d{0,14}$/', $value) && $cell->getDataType() === DataType::TYPE_NUMERIC) {
            $cell->setValueExplicit((int) $value, DataType::TYPE_NUMERIC);
            return;
        }
        $cell->setValueExplicit($value, DataType::TYPE_STRING);
    }

    private function temp(string $bytes, string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xsa_fix');
        $file = $path . '.' . $extension;
        rename($path, $file);
        file_put_contents($file, $bytes);
        return $file;
    }
}
