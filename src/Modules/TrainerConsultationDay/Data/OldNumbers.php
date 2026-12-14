<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * Whole numbers stored by older versions as "12345.000" (spreadsheet
 * numbers with the decimals of the display). Cleaned only where it is
 * safe: never in text files (CSV/TXT are read as text, "1.000" may mean
 * a thousand there), and only in columns whose values are all whole
 * numbers, at least one of them in the old form.
 */
final class OldNumbers
{
    private const OLD = '/^(-?\d+)\.000$/';
    private const WHOLE = '/^-?\d+(\.000)?$/';

    public static function isOld(string $value): bool
    {
        return preg_match(self::OLD, trim($value)) === 1;
    }

    /** "12345.000" => "12345"; other values unchanged. */
    public static function clean(string $value): string
    {
        return preg_match(self::OLD, trim($value), $m) === 1 ? $m[1] : $value;
    }

    /** CSV and TXT files are read as text: never cleaned. */
    public static function isTextFile(string $title): bool
    {
        return in_array(strtolower(pathinfo($title, PATHINFO_EXTENSION)), ['csv', 'txt'], true);
    }

    /**
     * Columns to clean: all non-empty values whole numbers, at least one old.
     *
     * @param list<list<string>> $rows
     * @return list<int> column indexes
     */
    public static function columns(array $rows): array
    {
        $whole = [];
        $old = [];
        foreach ($rows as $cells) {
            foreach ($cells as $index => $value) {
                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }
                $whole[$index] = ($whole[$index] ?? true) && preg_match(self::WHOLE, $value) === 1;
                if (self::isOld($value)) {
                    $old[$index] = true;
                }
            }
        }
        $columns = [];
        foreach ($old as $index => $true) {
            if ($whole[$index] ?? false) {
                $columns[] = (int) $index;
            }
        }
        sort($columns);
        return $columns;
    }

    /**
     * @param list<list<string>> $rows
     * @param list<int> $columns
     * @return array{0: list<list<string>>, 1: int} cleaned rows, number of changed cells
     */
    public static function cleanRows(array $rows, array $columns): array
    {
        $count = 0;
        foreach ($rows as $r => $cells) {
            foreach ($columns as $index) {
                $value = (string) ($cells[$index] ?? '');
                if (self::isOld($value)) {
                    $rows[$r][$index] = self::clean($value);
                    $count++;
                }
            }
        }
        return [$rows, $count];
    }
}
