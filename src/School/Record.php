<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Reads and changes ONE value of a student record (data = column of the
 * file => value). An "item" is a field of the plugin ("phone", "p1_email",
 * "c_name", …) or another column of the file ("col:Religion"). A field is
 * stored in its column of the file, else as a value added by hand
 * (ImportProfile::MANUAL . field, kept on the next upload).
 */
final class Record
{
    public const COLUMN = 'col:';

    /** Identify the student: shown, never changed (user decision 2026-12-17). */
    public const READ_ONLY = ['key', 'class'];
    public const STUDENT = ['last_name', 'first_name', 'salutation', 'birth_date', 'email', 'street', 'postal_code', 'city', 'phone', 'mobile'];
    public const PARENT = ['last_name', 'first_name', 'street', 'postal_code', 'city', 'phone', 'mobile', 'email'];
    public const COMPANY = ['c_name', 'c_street', 'c_postal_code', 'c_city', 'c_contact', 'c_phone', 'c_email'];

    /** @return list<string> fields of parent 1 or 2 */
    public static function parentFields(int $n): array
    {
        return array_map(static fn(string $f): string => 'p' . $n . '_' . $f, self::PARENT);
    }

    /**
     * Column an item is stored in.
     *
     * @param array<string, string|null> $map field => column
     */
    public static function column(array $map, string $item): string
    {
        if (str_starts_with($item, self::COLUMN)) {
            return substr($item, strlen(self::COLUMN));
        }
        $column = $map[$item] ?? null;
        return $column !== null && $column !== '' ? $column : ImportProfile::MANUAL . $item;
    }

    /**
     * @param array<string, string>      $data
     * @param array<string, string|null> $map
     */
    public static function value(array $data, array $map, string $item): string
    {
        return self::shown($item, trim((string) ($data[self::column($map, $item)] ?? '')));
    }

    /** A date of birth always reads 15.08.2008, however the file writes it (the stored text stays: it may be part of the key). */
    public static function shown(string $item, string $value): string
    {
        return $item === 'birth_date' ? (Student::parseDate($value)?->format('d.m.Y') ?? $value) : $value;
    }

    /**
     * The data with the new value (an empty value added by hand is removed).
     *
     * @param array<string, string>      $data
     * @param array<string, string|null> $map
     * @return array<string, string>
     */
    public static function set(array $data, array $map, string $item, string $value): array
    {
        $column = self::column($map, $item);
        $value = trim($value);
        if ($value === '' && str_starts_with($column, ImportProfile::MANUAL)) {
            unset($data[$column]);
            return $data;
        }
        $data[$column] = $value;
        return $data;
    }

    /**
     * Columns of the file that are no field of the plugin (shown as items "col:<column>").
     *
     * @param array<string, string>      $data
     * @param array<string, string|null> $map
     * @return list<string> items
     */
    public static function otherColumns(array $data, array $map): array
    {
        $mapped = array_filter(array_values($map), static fn(?string $c): bool => $c !== null && $c !== '');
        $items = [];
        foreach (array_keys($data) as $column) {
            $column = (string) $column;
            if (!str_starts_with($column, ImportProfile::MANUAL) && !in_array($column, $mapped, true)) {
                $items[] = self::COLUMN . $column;
            }
        }
        return $items;
    }

    /**
     * Every item of a group of students: the fields of the plugin (student,
     * parents, company) and the other columns of their files.
     *
     * @param list<\SchoolAdministration\Modules\Absent\Data\Student> $students
     * @param array<string, string|null> $map
     * @return list<string>
     */
    public static function allItems(array $students, array $map): array
    {
        $other = [];
        foreach ($students as $s) {
            foreach (self::otherColumns($s->row, $map) as $item) {
                $other[$item] = true;
            }
        }
        return array_merge(
            ['key', 'class'],
            self::STUDENT,
            self::parentFields(1),
            self::parentFields(2),
            self::COMPANY,
            array_keys($other)
        );
    }

    /** Language key of a field (null: another column, its name is the label). */
    public static function langKey(string $item): ?string
    {
        return str_starts_with($item, self::COLUMN) ? null : 'abs_col_' . $item;
    }
}
