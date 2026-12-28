<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

use SchoolAdministration\Import\Table;

/**
 * Reads the uploaded lists of the module (CSV or xlsx), header names in
 * German or English, any order:
 * - grade scales: "Skala;Note;Wert" (Wert optional if the grade is a number)
 * Rows are grouped by scale name in file order.
 */
final class GradeListImport
{
    private const SCALE_HEADERS = [
        'name' => ['skala', 'notenskala', 'scale', 'name'],
        'label' => ['note', 'grade', 'punkte', 'points'],
        'value' => ['wert', 'zahl', 'zahlenwert', 'value', 'number'],
    ];

    /**
     * @return array{groups: array<string, list<array{0: string, 1: float}>>, errors: list<int>}|null
     *         null if the file has no name and grade column
     */
    public static function scales(Table $table): ?array
    {
        return self::read($table, self::SCALE_HEADERS, static function (string $label, string $value): ?float {
            return GradeScale::parseNumber($value !== '' ? $value : $label);
        });
    }

    /** @return array<string, int> field => column index */
    public static function columns(array $header, array $headers): array
    {
        $map = [];
        foreach ($header as $i => $name) {
            $key = mb_strtolower(preg_replace('/[\s.\-_]+/u', '', (string) $name) ?? '');
            foreach ($headers as $field => $names) {
                if (!isset($map[$field]) && in_array($key, $names, true)) {
                    $map[$field] = (int) $i;
                    break;
                }
            }
        }
        return $map;
    }

    /**
     * @param callable(string, string): ?float $number label, value cell => number or null (error)
     * @return array{groups: array<string, list<array{0: string, 1: float}>>, errors: list<int>}|null
     */
    private static function read(Table $table, array $headers, callable $number): ?array
    {
        $map = self::columns($table->header, $headers);
        if (!isset($map['name'], $map['label'])) {
            return null;
        }
        $groups = [];
        $errors = [];
        foreach ($table->rows as $index => $row) {
            $cell = static fn(string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
            $name = $cell('name');
            $label = $cell('label');
            if ($name === '' && $label === '') {
                continue;
            }
            $value = $number($label, $cell('value'));
            if ($name === '' || $label === '' || $value === null) {
                $errors[] = $table->lineOf($index);
                continue;
            }
            $known = array_map(static fn(array $g): string => mb_strtolower($g[0]), $groups[$name] ?? []);
            if (!in_array(mb_strtolower($label), $known, true)) {
                $groups[$name][] = [$label, $value];
            }
        }
        return ['groups' => $groups, 'errors' => $errors];
    }
}
