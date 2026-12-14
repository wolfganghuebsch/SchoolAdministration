<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

/**
 * Suggests a standard field for each column header, rule based (no AI).
 */
final class ColumnMatcher
{
    /** Words that mark a column of the trainee (student). */
    private const TRAINEE_WORDS = ['schueler', 'azubi', 'auszubildend', 'lernend', 'student', 'trainee'];
    /** Words that mark a column of the trainer (contact person of the company). */
    private const TRAINER_WORDS = ['ausbilder', 'ausbildend', 'ansprechpartner', 'ansprechperson', 'betreuer', 'kontaktperson', 'trainer', 'contact'];
    /** Words that mark a column of the company. */
    private const COMPANY_WORDS = ['ausbildungsbetrieb', 'betrieb', 'firma', 'unternehmen', 'arbeitgeber', 'company', 'employer'];

    /**
     * Known names first (exact synonyms), then typical combined headers
     * such as "Betrieb Name", "Ausbilder Vorname" or "PLZ Betrieb".
     * Each standard field is suggested only once (first column wins).
     *
     * @param list<string> $header
     * @return array<int, StandardField|null> column index => suggested field
     */
    public function suggest(array $header): array
    {
        $result = array_fill_keys(array_keys($header), null);
        $used = [];
        foreach ([fn(string $n) => $this->matchExact($n), fn(string $n) => $this->matchCombined($n)] as $matcher) {
            foreach ($header as $index => $name) {
                if ($result[$index] !== null) {
                    continue;
                }
                $field = $matcher($name);
                if ($field !== null && !isset($used[$field->value])) {
                    $used[$field->value] = true;
                    $result[$index] = $field;
                }
            }
        }
        return $result;
    }

    public function match(string $columnName): ?StandardField
    {
        return $this->matchExact($columnName) ?? $this->matchCombined($columnName);
    }

    private function matchExact(string $columnName): ?StandardField
    {
        $normalized = self::normalize($columnName);
        if ($normalized === '') {
            return null;
        }
        foreach (StandardField::cases() as $field) {
            if (in_array($normalized, $field->synonyms(), true)) {
                return $field;
            }
        }
        return null;
    }

    /** Headers made of a subject (trainee, trainer, company) and a detail. */
    private function matchCombined(string $columnName): ?StandardField
    {
        $n = self::normalize($columnName);
        if ($n === '' || self::hasAny($n, ['geburt', 'eltern', 'erziehungsberechtigt'])) {
            return null;
        }
        if (self::hasAny($n, self::TRAINEE_WORDS)) {
            return match (true) {
                self::hasAny($n, ['vorname', 'rufname', 'firstname']) => StandardField::TRAINEE_FIRST_NAME,
                self::hasAny($n, ['klasse', 'class']) => StandardField::TRAINEE_CLASS,
                self::hasAny($n, ['login', 'benutzer', 'account', 'username']) => StandardField::TRAINEE_LOGIN,
                self::hasAny($n, ['nachname', 'name']) => StandardField::TRAINEE_LAST_NAME,
                default => null,
            };
        }
        if (self::hasAny($n, self::TRAINER_WORDS)) {
            return match (true) {
                self::hasAny($n, ['vorname', 'firstname']) => StandardField::TRAINER_FIRST_NAME,
                self::hasAny($n, ['anrede', 'salutation']) => StandardField::TRAINER_SALUTATION,
                self::hasAny($n, ['titel', 'title']) => StandardField::TRAINER_TITLE,
                self::hasAny($n, ['mail']) => StandardField::TRAINER_EMAIL,
                self::hasAny($n, ['telefon', 'tel', 'phone', 'fon']) => StandardField::TRAINER_PHONE,
                default => StandardField::TRAINER_LAST_NAME,
            };
        }
        $detail = self::detail($n);
        if (self::hasAny($n, self::COMPANY_WORDS)) {
            // "Betrieb Anrede": the salutation of the contact person of the company
            return $detail ?? (self::hasAny($n, ['anrede']) ? StandardField::TRAINER_SALUTATION : StandardField::COMPANY);
        }
        // a column only called "Anrede" is often the one of the trainee: not assigned
        return $detail ?? (self::hasAny($n, ['klasse']) ? StandardField::TRAINEE_CLASS : null);
    }

    /** Address and contact details (of the company or the trainer). */
    private static function detail(string $n): ?StandardField
    {
        return match (true) {
            self::hasAny($n, ['strasse', 'anschrift', 'adresse', 'street', 'address']) => StandardField::STREET,
            self::hasAny($n, ['plz', 'postleitzahl', 'postalcode', 'zip']) => StandardField::POSTAL_CODE,
            self::hasAny($n, ['mail']) => StandardField::TRAINER_EMAIL,
            self::hasAny($n, ['telefon', 'phone']) => StandardField::TRAINER_PHONE,
            self::hasAny($n, ['ort', 'stadt', 'city']) && !self::hasAny($n, ['sort', 'port', 'wort']) => StandardField::CITY,
            default => null,
        };
    }

    /** @param list<string> $words */
    private static function hasAny(string $normalized, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($normalized, $word)) {
                return true;
            }
        }
        return false;
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '*in' => '', ':in' => '', '/in' => '', '(in)' => '']);
        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
    }
}
