<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * The trainer of a company as the school program delivers it in ONE field
 * ("Herr Meyer", "herr meyer", "Hr. Dr. Meyer", "Meyer, Max", "Frau
 * Schulz / Herr Meyer", "Meyer 01234-567"; user decision 2026-12-27).
 * Clear cases are read (salutation word, title, "last, first"); a first
 * name never decides here (School\FirstNames only preselects a proposal in
 * the list, which counts once somebody saves it). Two persons, a phone number, an e-mail or a
 * department in the field make it unclear: the salutation stays neutral
 * and the name is printed as it is. Shared by Absentismus and Sprechtag.
 */
final class TrainerName
{
    private const TITLES = '/^(dr|prof|dipl|ing|mag|med|rer|nat|phil|habil)\b[\p{L}.\-]*\.?$/iu';
    private const PARTICLES = ['von', 'vom', 'zu', 'zum', 'zur', 'van', 'der', 'den', 'de', 'del', 'della', 'di', 'da', 'la', 'le', 'ten', 'ter', 'op'];
    private const UNCLEAR = '/\d|@|\/|;|&|\+|\bund\b|\bu\.\s|\boder\b|abteilung|\babt\.|personal|ausbildungsleit|ausbildung|sekretariat|zentrale|\bbüro\b|\bteam\b|\bgmbh\b|\bkg\b|\bag\b|\be\.\s?k\.|\bz\.\s?hd/iu';

    private function __construct(
        /** The field as delivered (spaces tidied, "z. Hd." in front removed). */
        public readonly string $raw,
        /** Student::MALE, FEMALE or UNKNOWN */
        public readonly string $gender,
        public readonly string $title,
        public readonly string $first,
        public readonly string $last,
        /** One person and nothing else in the field. */
        public readonly bool $clear,
        /** The gender was written in the field itself ("Herr …"). */
        public readonly bool $genderInField
    ) {
    }

    /**
     * @param string $explicit a salutation column of the list ("Herr", "w" …): wins over everything
     * @param string $chosen   Student::MALE / FEMALE chosen by hand for this trainer, else ''
     */
    public static function parse(string $value, string $explicit = '', string $chosen = ''): self
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', $value));
        $raw = trim((string) preg_replace('/^(z\.\s?hd\.?|zu h(ä|ae)nden)\s*(von\s+)?/iu', '', $raw));
        $gender = Student::UNKNOWN;
        $inField = false;
        $clear = $raw !== '' && preg_match(self::UNCLEAR, $raw) !== 1 && substr_count($raw, ',') <= 1;
        $words = $raw === '' ? [] : explode(' ', $raw);
        if ($words !== [] && ($g = self::genderWord($words[0])) !== Student::UNKNOWN) {
            $gender = $g;
            $inField = true;
            array_shift($words);
        }
        $rest = implode(' ', $words);
        // "Meyer, Max" -> Max Meyer
        if ($clear && str_contains($rest, ',')) {
            [$a, $b] = array_map('trim', explode(',', $rest, 2));
            $rest = trim($b . ' ' . $a);
            $words = $rest === '' ? [] : explode(' ', $rest);
        }
        $titles = [];
        while ($words !== [] && preg_match(self::TITLES, $words[0]) === 1) {
            $titles[] = array_shift($words);
        }
        // a second salutation word ("Herr Meyer Frau Schulz") or nothing left: unclear
        foreach ($words as $w) {
            if (self::genderWord($w) !== Student::UNKNOWN) {
                $clear = false;
            }
        }
        if ($words === []) {
            $clear = false;
        }
        $last = $words === [] ? '' : (string) array_pop($words);
        // "von Berg", "van der Meer", "de la Cruz": the particles belong to the last name
        while ($words !== [] && in_array(mb_strtolower(end($words)), self::PARTICLES, true)) {
            $last = array_pop($words) . ' ' . $last;
        }
        $first = implode(' ', $words);
        // "herr meyer": names in capitals, nothing else is changed
        if ($rest === mb_strtolower($rest)) {
            $title = static fn(string $v): string => implode(' ', array_map(
                static fn(string $w): string => in_array($w, self::PARTICLES, true) ? $w : mb_convert_case($w, MB_CASE_TITLE),
                $v === '' ? [] : explode(' ', $v)
            ));
            $first = $title($first);
            $last = $title($last);
        }
        if (($g = Student::genderOf($explicit)) !== Student::UNKNOWN) {
            $gender = $g;
        } elseif ($gender === Student::UNKNOWN && $clear && in_array($chosen, [Student::MALE, Student::FEMALE], true)) {
            $gender = $chosen;
        }
        if (!$clear && !$inField && Student::genderOf($explicit) === Student::UNKNOWN) {
            $gender = Student::UNKNOWN;
        }
        return new self($raw, $gender, implode(' ', $titles), $first, $last, $clear, $inField);
    }

    /** "Herr", "herrn", "Hr." … */
    private static function genderWord(string $word): string
    {
        $w = mb_strtolower(trim($word));
        return in_array($w, ['herrn', 'hrn', 'hrn.'], true) ? Student::MALE : Student::genderOf($w);
    }

    /** The name without the salutation word: "Dr. Max Meyer". */
    public function name(): string
    {
        return $this->clear ? trim(implode(' ', array_filter([$this->title, $this->first, $this->last], 'strlen'))) : $this->raw;
    }

    /** Title and last name for the salutation: "Dr. Meyer". */
    public function lastWithTitle(): string
    {
        return trim($this->title . ' ' . $this->last);
    }

    public function isEmpty(): bool
    {
        return $this->raw === '';
    }

    /** Needs a choice by hand (or a correction of the field). */
    public function isOpen(): bool
    {
        return !$this->isEmpty() && $this->gender === Student::UNKNOWN;
    }

    /**
     * The line below the company (DIN 5008): "Herrn Dr. Max Meyer", "Frau
     * Eva Schulz", without a known gender only the name. An unclear field
     * is printed as it is ("Herr" in front still becomes "Herrn").
     */
    public function addressLine(string $male, string $female): string
    {
        if ($this->isEmpty()) {
            return '';
        }
        $word = match ($this->gender) {
            Student::MALE => $male,
            Student::FEMALE => $female,
            default => '',
        };
        if (!$this->clear) {
            return $this->genderInField ? trim($word . ' ' . implode(' ', array_slice(explode(' ', $this->raw), 1))) : $this->raw;
        }
        return trim($word . ' ' . $this->name());
    }

    /** "Sehr geehrter Herr Dr. Meyer" from the text blocks; unknown gender, unclear field or no name: $neutral. */
    public function salutation(string $maleText, string $femaleText, string $neutral): string
    {
        if (!$this->clear || $this->last === '' || $this->gender === Student::UNKNOWN) {
            return trim($neutral);
        }
        $text = $this->gender === Student::MALE ? $maleText : $femaleText;
        if (trim($text) === '') {
            return trim($neutral);
        }
        return trim((string) preg_replace('/ {2,}/u', ' ', strtr($text, [
            '{Vorname}' => $this->first,
            '{Nachname}' => $this->lastWithTitle(),
            '{Ausbilder}' => $this->lastWithTitle(),
        ])));
    }

    /**
     * Key of a choice: company and trainer, tidied, as a hash (a name in
     * two companies is two trainers; no name is stored in plain text).
     */
    public static function key(string $company, string $contact): string
    {
        $n = static fn(string $v): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v)));
        return sha1($n($company) . '|' . $n(self::parse($contact)->name()));
    }
}
