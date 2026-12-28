<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Import\Table;
use SchoolAdministration\Modules\Absent\Data\ExportProfile;

/**
 * Reads the class master data of one class (Verwaltung › Klassenstammdaten,
 * one object = one class), exported from the school administration program.
 * Known columns by a format of the administration or by their usual names
 * (Klasse, Schülernummer, Nachname, Vorname, Geburtsdatum); every other
 * column is kept as it is (the modules map what they need).
 *
 * A student is recognised again by the Schülernummer, else by last name,
 * first name and date of birth (same key as in the module Absentismus).
 */
final class ClassListImport
{
    public const CLASS_FIELD = 'class';
    public const KEY = 'key';
    public const LAST_NAME = 'last_name';
    public const FIRST_NAME = 'first_name';
    public const BIRTH_DATE = 'birth_date';

    /** Usual column names per field (compared without case, spaces, dots, hyphens; ä = ae …). */
    private const NAMES = [
        self::CLASS_FIELD => ['klasse', 'class', 'lerngruppe', 'klassenbezeichnung'],
        self::KEY => ['schuelernummer', 'schuelernr', 'schuelerid', 'schuelerkennung', 'studentid', 'studentnumber', 'nummer', 'nr', 'id'],
        self::LAST_NAME => ['nachname', 'familienname', 'name', 'lastname', 'surname'],
        self::FIRST_NAME => ['vorname', 'rufname', 'firstname', 'givenname'],
        self::BIRTH_DATE => ['geburtsdatum', 'gebdatum', 'geburtstag', 'birthdate', 'dateofbirth', 'birthday'],
    ];

    public static function normalize(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return (string) preg_replace('/[^a-z0-9]/', '', $name);
    }

    /**
     * Column (header text) per known field, the first match wins.
     *
     * @param list<string> $header
     * @return array<string, string> field => header text
     */
    public static function columns(array $header): array
    {
        $columns = [];
        foreach (self::NAMES as $field => $names) {
            foreach ($header as $column) {
                if (in_array(self::normalize((string) $column), $names, true) && !in_array($column, $columns, true)) {
                    $columns[$field] = (string) $column;
                    break;
                }
            }
            // a value added by hand (Verwaltung › Klassenstammdaten)
            $manual = \SchoolAdministration\Modules\Absent\Data\ImportProfile::MANUAL . $field;
            if (!isset($columns[$field]) && in_array($manual, $header, true)) {
                $columns[$field] = $manual;
            }
        }
        return $columns;
    }

    /**
     * Columns read with a format of the class master data (Administration ›
     * Formate der Klassenstammdaten): its column where the file has it,
     * else the usual name. The class column is always found by its usual names.
     *
     * @param list<string> $header
     * @return array<string, string> field => header text
     */
    public static function columnsFor(array $header, ?ExportProfile $profile): array
    {
        $columns = self::columns($header);
        if ($profile === null) {
            return $columns;
        }
        $map = $profile->mapFor($header);
        foreach ([self::CLASS_FIELD, self::KEY, self::LAST_NAME, self::FIRST_NAME, self::BIRTH_DATE] as $field) {
            if (($map[$field] ?? null) !== null && $map[$field] !== '') {
                $columns[$field] = (string) $map[$field];
            }
        }
        return $columns;
    }

    /**
     * "automatisch erkennen": the format whose columns are all in the file
     * (the one using most columns wins), null if none fits.
     *
     * @param list<string>        $header
     * @param list<ExportProfile> $profiles
     */
    public static function detect(array $header, array $profiles): ?ExportProfile
    {
        $best = null;
        $bestCount = 0;
        foreach ($profiles as $profile) {
            if ($profile->missingIn($header) !== []) {
                continue;
            }
            $count = count(array_filter($profile->map, static fn(?string $c): bool => $c !== null && $c !== ''));
            if ($count > $bestCount) {
                $best = $profile;
                $bestCount = $count;
            }
        }
        return $best;
    }

    /** A usable list has at least last and first name. */
    public static function usable(array $columns): bool
    {
        return isset($columns[self::LAST_NAME], $columns[self::FIRST_NAME]);
    }

    /**
     * @param array<string, string> $data    header text => value
     * @param array<string, string> $columns field => header text
     */
    public static function value(array $data, array $columns, string $field): string
    {
        return isset($columns[$field]) ? trim((string) ($data[$columns[$field]] ?? '')) : '';
    }

    /** @param array<string, string> $data header text => value */
    public static function keyOf(array $data, array $columns): string
    {
        // values added by hand ("@field") never count for recognising a student
        $columns = array_filter($columns, static fn($c): bool => !str_starts_with((string) $c, \SchoolAdministration\Modules\Absent\Data\ImportProfile::MANUAL));
        $nr = self::value($data, $columns, self::KEY);
        if ($nr !== '') {
            return 'nr:' . mb_substr($nr, 0, 100);
        }
        return 'h:' . sha1(mb_strtolower(self::value($data, $columns, self::LAST_NAME) . '|'
            . self::value($data, $columns, self::FIRST_NAME) . '|' . self::value($data, $columns, self::BIRTH_DATE)));
    }

    /**
     * Rows by student key (a key twice: the last row wins). A list is
     * always taken as a whole (user decision 2026-12-17: an export is
     * always for one class; several are merged into the group); only if a
     * class is given and the file has a column "Klasse", the rows of other
     * classes are left out ("other"). Rows without any name are skipped;
     * "classes" counts the rows per class of the file.
     *
     * @param array<string, string>|null $columns field => header text (null: usual names)
     * @return array{rows: array<string, array<string, string>>, skipped: list<int>, other: int, classes: array<string, int>}
     */
    public static function parse(Table $table, string $class, ?array $columns = null): array
    {
        $columns ??= self::columns($table->header);
        $rows = [];
        $skipped = [];
        $other = 0;
        foreach ($table->rows as $i => $row) {
            $data = [];
            foreach ($table->header as $c => $column) {
                $column = trim((string) $column);
                if ($column !== '') {
                    $data[$column] = trim((string) ($row[$c] ?? ''));
                }
            }
            $named = self::value($data, $columns, self::LAST_NAME) !== '' || self::value($data, $columns, self::FIRST_NAME) !== '';
            if (!$named) {
                $skipped[] = $table->lineOf($i);
                continue;
            }
            if ($class !== '' && isset($columns[self::CLASS_FIELD]) && self::findTitle([self::value($data, $columns, self::CLASS_FIELD)], $class) === null) {
                $other++;
                continue;
            }
            $rows[self::keyOf($data, $columns)] = $data;
        }
        $classes = [];
        foreach ($rows as $data) {
            $name = self::value($data, $columns, self::CLASS_FIELD);
            if ($name !== '') {
                $classes[$name] = ($classes[$name] ?? 0) + 1;
            }
        }
        ksort($classes, SORT_NATURAL | SORT_FLAG_CASE);
        return ['rows' => $rows, 'skipped' => $skipped, 'other' => $other, 'classes' => $classes];
    }

    /** @param list<string> $titles */
    public static function findTitle(array $titles, string $title): ?string
    {
        foreach ($titles as $t) {
            if (mb_strtolower(trim((string) $t)) === mb_strtolower(trim($title))) {
                return (string) $t;
            }
        }
        return null;
    }

    /**
     * What an upload changes in one class: new students, known ones updated,
     * known ones (not archived) missing in the file. Nobody is removed.
     *
     * @param list<string> $known       keys of the stored students
     * @param list<string> $archived    keys of the archived ones among them
     * @param list<string> $uploaded    keys in the file
     * @return array{new: int, updated: int, missing: int}
     */
    public static function plan(array $known, array $archived, array $uploaded): array
    {
        $uploaded = array_values(array_unique($uploaded));
        $active = array_diff($known, $archived);
        return [
            'new' => count(array_diff($uploaded, $known)),
            'updated' => count(array_intersect($uploaded, $known)),
            'missing' => count(array_diff($active, $uploaded)),
        ];
    }
}
