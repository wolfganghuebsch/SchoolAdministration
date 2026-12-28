<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Fills an Excel file of the school: "[Name]" in a cell becomes the value,
 * the look of the cell stays. A row with a placeholder of a list is repeated
 * for each of its rows; a placeholder with several values goes on to the
 * right, one per column. A placeholder without a value leaves the cell empty.
 */
final class SheetFiller
{
    private const PLACEHOLDER = '/\[([^\[\]]+)\]/u';

    /** @return list<string> the placeholders of a file, each once */
    public static function placeholders(string $xlsx): array
    {
        $found = [];
        $file = self::open($xlsx);
        foreach ($file->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates(false) as $at) {
                foreach (self::in(self::text($sheet, $at)) as $name) {
                    $found[self::key($name)] ??= $name;
                }
            }
        }
        $file->disconnectWorksheets();
        return array_values($found);
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * @param array<string, mixed> $values name => text, number, day or a list of them
     * @param list<list<array<string, mixed>>> $lists each a list of rows with the same names
     * @param list<list<string>> $names of each list, also when it is empty
     */
    public static function fill(string $xlsx, array $values, array $lists, array $names): string
    {
        $keyed = static fn(array $row): array => array_combine(array_map(self::key(...), array_keys($row)), array_values($row));
        $values = $keyed($values);
        $lists = array_map(static fn(array $rows): array => array_map($keyed, $rows), $lists);
        $names = array_map(static fn(array $own): array => array_map(self::key(...), $own), $names);
        $file = self::open($xlsx);
        foreach ($file->getAllSheets() as $sheet) {
            for ($r = $sheet->getHighestDataRow(); $r >= 1; $r--) {
                self::row($sheet, $r, $values, $lists, $names);
            }
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_sf');
        try {
            $writer = new Xlsx($file);
            $writer->setIncludeCharts(true);
            // formulas are worked out by Excel when the file is opened
            $writer->setPreCalculateFormulas(false);
            $writer->save($tmp);
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
            $file->disconnectWorksheets();
        }
    }

    private static function open(string $xlsx): Spreadsheet
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_sf');
        try {
            file_put_contents($tmp, $xlsx);
            $reader = IOFactory::createReader('Xlsx');
            $reader->setIncludeCharts(true);
            return $reader->load($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** Formulas have brackets of their own and are left alone. */
    private static function text(Worksheet $sheet, string $at): string
    {
        $cell = $sheet->getCell($at);
        $value = $cell->getValue();
        return $cell->getDataType() === DataType::TYPE_FORMULA ? '' : ($value instanceof RichText ? $value->getPlainText() : (is_string($value) ? $value : ''));
    }

    /** @return list<string> */
    private static function in(string $text): array
    {
        return preg_match_all(self::PLACEHOLDER, $text, $m) ? $m[1] : [];
    }

    private static function row(Worksheet $sheet, int $r, array $values, array $lists, array $names): void
    {
        $cells = [];
        $last = Coordinate::columnIndexFromString($sheet->getHighestDataColumn($r));
        for ($c = 1; $c <= $last; $c++) {
            $text = self::text($sheet, Coordinate::stringFromColumnIndex($c) . $r);
            if (self::in($text) !== []) {
                $cells[$c] = $text;
            }
        }
        if ($cells === []) {
            return;
        }
        $used = array_map(self::key(...), self::in(implode('', $cells)));
        $rows = [[]];
        foreach ($names as $i => $own) {
            if (array_intersect($used, $own) !== []) {
                $rows = $lists[$i] !== [] ? $lists[$i] : [[]];
                break;
            }
        }
        if (count($rows) > 1) {
            self::repeat($sheet, $r, count($rows), $last);
        }
        foreach ($rows as $i => $row) {
            // from the right, so that a list going on to the right ends up in front
            foreach (array_reverse($cells, true) as $c => $text) {
                self::put($sheet, $c, $r + $i, $text, $row + $values);
            }
        }
    }

    /** The row n times, with its look, texts, formulas and joined cells. */
    private static function repeat(Worksheet $sheet, int $r, int $n, int $last): void
    {
        $sheet->insertNewRowBefore($r + 1, $n - 1);
        $height = $sheet->getRowDimension($r)->getRowHeight();
        $merged = array_values(array_filter(array_keys($sheet->getMergeCells()), static fn(string $range): bool => preg_match('/^[A-Z]+' . $r . ':[A-Z]+' . $r . '$/', $range) === 1));
        for ($c = 1; $c <= $last; $c++) {
            $column = Coordinate::stringFromColumnIndex($c);
            $sheet->duplicateStyle($sheet->getStyle($column . $r), $column . $r . ':' . $column . ($r + $n - 1));
            $from = $sheet->getCell($column . $r);
            $value = $from->getValue();
            if ($value === null) {
                continue;
            }
            for ($i = 1; $i < $n; $i++) {
                $copy = $from->getDataType() === DataType::TYPE_FORMULA
                    ? \PhpOffice\PhpSpreadsheet\ReferenceHelper::getInstance()->updateFormulaReferences($value, 'A1', 0, $i)
                    : $value;
                $sheet->setCellValueExplicit($column . ($r + $i), $copy, $from->getDataType());
            }
        }
        for ($i = 1; $i < $n; $i++) {
            $sheet->getRowDimension($r + $i)->setRowHeight($height);
            foreach ($merged as $range) {
                $sheet->mergeCells((string) preg_replace('/\d+/', (string) ($r + $i), $range));
            }
        }
    }

    private static function put(Worksheet $sheet, int $c, int $r, string $text, array $values): void
    {
        $value = preg_match('/^\s*\[([^\[\]]+)\]\s*$/u', $text, $m) === 1 ? $values[self::key($m[1])] ?? '' : null;
        if ($value === null) {
            $value = trim((string) preg_replace_callback(self::PLACEHOLDER, static function (array $m) use ($values): string {
                $v = $values[self::key($m[1])] ?? '';
                return implode(', ', array_map(static fn(mixed $one): string => $one instanceof \DateTimeInterface ? $one->format('d.m.Y') : (string) $one, is_array($v) ? $v : [$v]));
            }, $text));
        }
        $list = is_array($value) ? array_values($value) : [$value];
        $first = Coordinate::stringFromColumnIndex($c);
        foreach ($list === [] ? [''] : $list as $i => $one) {
            $column = Coordinate::stringFromColumnIndex($c + $i);
            if ($i > 0) {
                $sheet->duplicateStyle($sheet->getStyle($first . $r), $column . $r);
                $sheet->getColumnDimension($column)->setWidth($sheet->getColumnDimension($first)->getWidth());
            }
            if ($one instanceof \DateTimeInterface) {
                $sheet->setCellValueExplicit($column . $r, Date::PHPToExcel($one), DataType::TYPE_NUMERIC);
                $format = $sheet->getStyle($column . $r)->getNumberFormat();
                if (in_array($format->getFormatCode(), ['General', '@'], true)) {
                    $format->setFormatCode('dd.mm.yyyy');
                }
            } elseif (is_int($one)) {
                $sheet->setCellValueExplicit($column . $r, $one, DataType::TYPE_NUMERIC);
            } else {
                // always as text: "=…" in a remark must never become a formula
                $sheet->setCellValueExplicit($column . $r, $one === '' ? null : $one, $one === '' ? DataType::TYPE_NULL : DataType::TYPE_STRING);
            }
        }
    }
}
