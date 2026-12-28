<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * What the module reads from a class list and under which column names the
 * school administration program usually exports it (BBS-Verwaltung:
 * "Schülerdaten"). Used for the suggestion of an export template; columns
 * are found by name (case, spaces, "_", "-" and umlauts do not matter).
 */
final class ImportProfile
{
    /**
     * No field is required (user decision 2026-12-16): the program is
     * expected to deliver the data; what is missing is added by hand
     * (Verwaltung › Klassenstammdaten, stored under MANUAL . field).
     */
    public const REQUIRED = [];
    /** Prefix of a value added by hand for a field the file has no column for. */
    public const MANUAL = '@';

    /** field => column names of the program (first one is the usual name) */
    private const BBS = [
        'class' => ['Klasse', 'Klassenbezeichnung', 'Lerngruppe'],
        'key' => ['Nr', 'Schülernummer', 'ID'],
        'last_name' => ['Name', 'Nachname'],
        'first_name' => ['Vorname'],
        'salutation' => ['Anrede', 'Geschlecht'],
        'birth_date' => ['Geburtstag', 'Geburtsdatum', 'Geb_Dat'],
        'email' => ['Mail', 'E-Mail'],
        'street' => ['Strasse', 'Straße'],
        'postal_code' => ['PLZ'],
        'city' => ['Ort'],
        'phone' => ['Tel', 'Telefon'],
        'mobile' => ['Mobil', 'Handy'],
        'p1_last_name' => ['ErzBer1Name'],
        'p1_first_name' => ['ErzBer1Vorname'],
        'p1_street' => ['ErzBer1Strasse'],
        'p1_postal_code' => ['ErzBer1PLZ'],
        'p1_city' => ['ErzBer1Ort'],
        'p1_phone' => ['ErzBer1Tel'],
        'p1_mobile' => ['ErzBer1Mobil'],
        'p1_email' => ['ErzBer1Mail', 'ErzBer1EMail'],
        'p2_last_name' => ['ErzBer2Name'],
        'p2_first_name' => ['ErzBer2Vorname'],
        'p2_street' => ['ErzBer2Strasse'],
        'p2_postal_code' => ['ErzBer2PLZ'],
        'p2_city' => ['ErzBer2Ort'],
        'p2_phone' => ['ErzBer2Tel'],
        'p2_mobile' => ['ErzBer2Mobil'],
        'p2_email' => ['ErzBer2Mail', 'ErzBer2EMail'],
        'c_name' => ['Betr1Name', 'Betrieb', 'Ausbildungsbetrieb'],
        'c_street' => ['Betr1Strasse'],
        'c_postal_code' => ['Betr1PLZ'],
        'c_city' => ['Betr1Ort'],
        'c_contact' => ['Betr1Anspr', 'Ansprechpartner'],
        'c_contact_salutation' => ['Betr1AnsprAnrede', 'Anrede Ausbilder', 'Ausbilder Anrede', 'Anrede Ansprechpartner'],
        'c_phone' => ['Betr1Tel1', 'Betr1Tel'],
        'c_email' => ['Betr1Mail'],
    ];

    /** @return list<string> all fields in display order */
    public static function fields(): array
    {
        return array_keys(self::BBS);
    }

    /** @return list<string> usual column names of a field */
    public static function columnsOf(string $field): array
    {
        return self::BBS[$field] ?? [];
    }

    /**
     * Suggestion: column per field found in the header by the usual names;
     * null where none fits. A saved choice wins if its column is there.
     *
     * @param list<string>               $header
     * @param array<string, string|null> $saved field => column chosen by hand
     * @return array<string, string|null>
     */
    public static function map(array $header, array $saved = []): array
    {
        $byKey = [];
        foreach ($header as $column) {
            $byKey[self::key((string) $column)] ??= (string) $column;
        }
        $map = [];
        foreach (self::BBS as $field => $names) {
            $chosen = $saved[$field] ?? null;
            if ($chosen !== null && $chosen !== '' && in_array($chosen, $header, true)) {
                $map[$field] = $chosen;
                continue;
            }
            $map[$field] = null;
            foreach ($names as $name) {
                if (isset($byKey[self::key($name)])) {
                    $map[$field] = $byKey[self::key($name)];
                    break;
                }
            }
            // a value added by hand (no column in the file)
            if ($map[$field] === null && in_array(self::MANUAL . $field, $header, true)) {
                $map[$field] = self::MANUAL . $field;
            }
        }
        return $map;
    }

    /**
     * @param array<string, string|null> $map
     * @return list<string> required fields without a column
     */
    public static function missing(array $map): array
    {
        return array_values(array_filter(self::REQUIRED, static fn(string $f): bool => ($map[$f] ?? null) === null));
    }

    public static function key(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return (string) preg_replace('/[\s_.\-]+/u', '', $name);
    }
}
