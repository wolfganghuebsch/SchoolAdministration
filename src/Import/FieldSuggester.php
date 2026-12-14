<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

/**
 * Suggests a data column for each field of the letter template, with
 * rules only (no AI):
 * 1. by name: prefixes like "Betr1", "Azubi", "Ausb", digits, "_" and "-"
 *    are removed, German synonyms and abbreviations are known
 *    ("Betr1Name" -> [Betrieb], "Betr1Anspr" -> [Ansprechpartner]),
 * 2. by content as fallback: 5 digits -> postal code, "@" -> e-mail,
 *    street pattern -> street, company forms (GmbH, KG, ...) -> company,
 *    "Herr/Frau ..." -> contact person.
 * Every field gets at most one column and every column at most one field,
 * the best score first.
 */
final class FieldSuggester
{
    private const SCORE_EQUAL = 100;
    private const SCORE_NAME = 80;
    private const SCORE_CONTENT = 40;
    /** Share of the sample values that must fit a content pattern. */
    private const CONTENT_SHARE = 0.6;

    /** Meaning => known names (normalized with ColumnMatcher::normalize). */
    private const CONCEPTS = [
        'company' => ['betrieb', 'firma', 'betriebsname', 'firmenname', 'firmierung', 'unternehmen', 'ausbildungsbetrieb', 'company'],
        'contact' => ['ansprechpartner', 'ansprechpartnerin', 'ansprechperson', 'anspr', 'ansprechp', 'ansprpartner', 'kontakt', 'kontaktperson', 'ausbilder', 'ausbilderin', 'ausbildende', 'ausbildender', 'contact'],
        'street' => ['strasse', 'str', 'strassehausnummer', 'strassenr', 'strhnr', 'anschrift', 'adresse', 'street'],
        'postal_code' => ['plz', 'postleitzahl', 'zip', 'postalcode'],
        'city' => ['ort', 'stadt', 'wohnort', 'city'],
        'phone' => ['telefon', 'tel', 'telefonnummer', 'telnr', 'fon', 'phone'],
        'email' => ['email', 'mail', 'emailadresse', 'mailadresse'],
        'salutation' => ['anrede'],
        'first_name' => ['vorname'],
        'last_name' => ['nachname', 'familienname'],
        'class' => ['klasse'],
    ];
    /** Prefixes of a group of columns (e.g. "Betr1Name"). */
    private const PREFIXES = ['betrieb', 'betr', 'firma', 'azubi', 'ausbilder', 'ausb', 'schueler'];
    /** "Name" after these prefixes means the company / the contact person. */
    private const NAME_AFTER = ['betrieb' => 'company', 'betr' => 'company', 'firma' => 'company', 'ausbilder' => 'contact', 'ausb' => 'contact'];

    /**
     * @param list<string> $fields  field names of the template (without those already assigned)
     * @param list<string> $columns columns that are still free
     * @param array<string, list<string>> $samples column => some values of the data
     * @return array<string, string> field name => column
     */
    public function suggest(array $fields, array $columns, array $samples = []): array
    {
        $candidates = [];
        foreach ($fields as $f => $field) {
            foreach ($columns as $c => $column) {
                $score = $this->score($field, $column, $samples[$column] ?? []);
                if ($score > 0) {
                    // equal scores: order of the template, then of the columns
                    $candidates[] = [$score, -$f, -$c, $field, $column];
                }
            }
        }
        rsort($candidates);
        $result = [];
        $used = [];
        foreach ($candidates as [, , , $field, $column]) {
            if (!isset($result[$field]) && !isset($used[$column])) {
                $result[$field] = $column;
                $used[$column] = true;
            }
        }
        // in the order of the template
        return array_filter(array_replace(array_fill_keys($fields, null), $result), static fn($c) => $c !== null);
    }

    /** @param list<string> $samples */
    public function score(string $field, string $column, array $samples = []): int
    {
        $f = ColumnMatcher::normalize($field);
        $c = ColumnMatcher::normalize($column);
        if ($f === '' || $c === '') {
            return 0;
        }
        if ($f === $c) {
            return self::SCORE_EQUAL;
        }
        $concept = self::conceptOf($field);
        if ($concept === null) {
            return 0;
        }
        if (self::conceptOf($column) === $concept) {
            return self::SCORE_NAME;
        }
        return self::conceptOfValues($samples) === $concept ? self::SCORE_CONTENT : 0;
    }

    /** Meaning of a field or column name, null if unknown. */
    public static function conceptOf(string $name): ?string
    {
        $n = ColumnMatcher::normalize($name);
        $found = self::lookup($n);
        if ($found !== null) {
            return $found;
        }
        // prefix ("Betr1", "Azubi_") and digits removed
        foreach (self::PREFIXES as $prefix) {
            if (preg_match('/^' . $prefix . '\d*(.+)$/', $n, $m)) {
                $rest = (string) preg_replace('/^\d+|\d+$/', '', $m[1]);
                if ($rest === 'name' && isset(self::NAME_AFTER[$prefix])) {
                    return self::NAME_AFTER[$prefix];
                }
                if (($found = self::lookup($rest)) !== null) {
                    return $found;
                }
            }
        }
        return self::lookup((string) preg_replace('/\d+/', '', $n));
    }

    /**
     * Meaning by the values: most of them look like a postal code, an
     * e-mail address, a street, a company or a contact person.
     *
     * @param list<string> $values
     */
    public static function conceptOfValues(array $values): ?string
    {
        $values = array_values(array_filter(array_map('trim', $values), 'strlen'));
        if ($values === []) {
            return null;
        }
        $patterns = [
            'postal_code' => '/^\d{5}$/',
            'email' => '/@/',
            'street' => '/(str\.?|straße|strasse|weg|allee|platz|ring|gasse|damm|ufer|chaussee)\s*\d+\s*[a-z]?$/iu',
            'company' => '/(\bgmbh\b|\be\.\s?k\.?|\bkg\b|\bag\b|\bohg\b|\bgbr\b|&\s?co\b|\bmbh\b|\bug\b|\be\.\s?v\.?)/iu',
            'contact' => '/^(herr|frau)\s+\S+/iu',
        ];
        foreach ($patterns as $concept => $pattern) {
            $hits = count(array_filter($values, static fn(string $v) => (bool) preg_match($pattern, $v)));
            if ($hits / count($values) >= self::CONTENT_SHARE) {
                return $concept;
            }
        }
        return null;
    }

    private static function lookup(string $normalized): ?string
    {
        foreach (self::CONCEPTS as $concept => $names) {
            if (in_array($normalized, $names, true)) {
                return $concept;
            }
        }
        return null;
    }
}
