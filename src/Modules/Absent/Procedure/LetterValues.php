<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Letters\Salutation;
use SchoolAdministration\Letters\DateSwitch;
use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Values of the merge fields of one letter, following the field assignment
 * of the procedure step. Dates follow the date switch of the field
 * (e.g. dd.MM.yy). Corrections from the check page win; those of the
 * letter (dates, absences) before those of the procedure.
 */
final class LetterValues
{
    /** Kinds whose correction belongs to the letter, not to the whole procedure. */
    public const LETTER_KINDS = [FieldAssignment::LETTER_DATE, FieldAssignment::STAGE_DATE, FieldAssignment::INPUT];
    public const LETTER_SPECIALS = ['absences', 'partial', 'absent_since'];
    /** Fields of the address and the salutation. */
    public const ADDRESS_SPECIALS = ['address_word', 'salutation', 'addressee_name', 'addressee_street', 'addressee_city'];
    /** ProcedureLetter::$recipient of a letter to the training company (vocational school). */
    public const COMPANY = 'company';

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields template fields in document order
     * @param array<string, FieldAssignment> $assignment field name => assignment
     * @param array<int, \DateTimeImmutable> $stageDates position => date of the earlier letter
     * @param callable(string): string $textBlock text block by key
     * @param array<string, string> $corrections field name => value
     * @param array<string, string> $following field name => the field right behind it in the template (Letters\Salutation)
     * @param string $trainerChoice salutation of the trainer chosen by hand (letters to the company)
     * @param string $teacherEmail e-mail of the person who writes the letter («Email_L», School\LetterEmail)
     * @return list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool, raw: string, instruction: string}>
     */
    public static function compute(
        array $fields,
        array $assignment,
        Student $student,
        string $className,
        string $teacherName,
        string $teacherInitials,
        ProcedureLetter $letter,
        array $stageDates,
        callable $textBlock,
        array $corrections,
        array $following = [],
        string $trainerChoice = '',
        string $teacherEmail = ''
    ): array {
        $rows = [];
        $seen = [];
        $addressee = self::addressee($student, $letter);
        // the salutation of the trainer chosen by hand (School\TrainerSalutations)
        $addressee['chosen'] = $trainerChoice;
        $addressee['teacher_email'] = $teacherEmail;
        // a letter to the company: what the teacher corrected for the parents never goes into its address
        $company = $addressee['who'] === 'company';
        foreach ($fields as $field) {
            // the exact name: a template may have "Datum" and "DATUM" with different meanings
            $name = $field['name'];
            $key = $name;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $a = $assignment[$name] ?? new FieldAssignment(FieldAssignment::NONE);
            // a column the student list does not have, for a field with a usual meaning
            // (e.g. «Von», «Rueckgabe_bis» of an older assignment): that meaning
            if ($a->kind === FieldAssignment::COLUMN && !self::hasColumn($student, $a->param !== '' ? $a->param : $name)) {
                $a = FieldAssignment::known($name) ?? $a;
            }
            $instruction = $field['instruction'];
            if ($a->kind === FieldAssignment::INPUT) {
                // entered on the letter page; without an entry the proposal
                $raw = $corrections[$key] ?? self::proposal($a->param, $letter);
                $value = self::inputValue($a, $raw, $instruction);
                $rows[] = ['name' => $name, 'key' => $key, 'value' => $value, 'computed' => $value, 'assignment' => $a, 'corrected' => false, 'raw' => $raw, 'instruction' => $instruction];
                continue;
            }
            $value = match ($a->kind) {
                FieldAssignment::LETTER_DATE => DateSwitch::format($letter->letterDay(), $instruction),
                FieldAssignment::STAGE_DATE => isset($stageDates[(int) $a->param]) ? DateSwitch::format($stageDates[(int) $a->param], $instruction) : '',
                FieldAssignment::TEXT_BLOCK => self::fill($textBlock($a->param), $addressee),
                FieldAssignment::COLUMN => self::column($student, $a->param !== '' ? $a->param : $name),
                FieldAssignment::SPECIAL => self::special($a->param, $student, $className, $teacherName, $teacherInitials, $letter, $addressee, $textBlock, $instruction, Salutation::isNameField($following[$name] ?? '')),
                default => '',
            };
            $own = !$company || $a->kind !== FieldAssignment::SPECIAL || !in_array($a->param, self::ADDRESS_SPECIALS, true);
            $corrected = $own && array_key_exists($key, $corrections) && $corrections[$key] !== $value;
            $rows[] = [
                'name' => $name,
                'key' => $key,
                'value' => $corrected ? $corrections[$key] : $value,
                'computed' => $value,
                'assignment' => $a,
                'corrected' => $corrected,
                'raw' => '',
                'instruction' => $instruction,
            ];
        }
        return $rows;
    }

    /** Whether the correction of this assignment is kept with the letter (else with the procedure). */
    public static function belongsToLetter(FieldAssignment $a): bool
    {
        return in_array($a->kind, self::LETTER_KINDS, true)
            || ($a->kind === FieldAssignment::SPECIAL && in_array($a->param, self::LETTER_SPECIALS, true));
    }

    /**
     * Who gets the letter, fixed by the age on the letter date: a minor's
     * parent 1 (salutation "family": both parents, both names if they
     * differ, address of parent 1), an adult the student. Computed anew
     * each time, so a birthday between two letters is taken into account.
     *
     * In the vocational school the letter goes to the training company
     * only, never to the student or the parents (user decision 2026-12-27):
     * company name, the trainer as contact person, the company's address.
     *
     * @return array{who: string, kind: string, first: string, last: string, street: string, city: string, company?: string}
     */
    public static function addressee(Student $student, ProcedureLetter $letter): array
    {
        if ($letter->recipient === self::COMPANY) {
            return [
                'who' => 'company',
                'kind' => 'company',
                'first' => '',
                'last' => $student->get('c_contact'),
                'street' => $student->get('c_street'),
                'city' => trim($student->get('c_postal_code') . ' ' . $student->get('c_city')),
                'company' => $student->get('c_name'),
            ];
        }
        $p1 = $student->parent(1);
        $minor = $student->isMinorOn($letter->letterDay()) ?? ($letter->group !== 'adult');
        if (!$minor || $p1 === null) {
            return [
                'who' => 'student',
                'kind' => $letter->salutation === 'family' ? 'neutral' : $letter->salutation,
                'first' => $student->firstName(),
                'last' => $student->lastName(),
                'street' => $student->get('street'),
                'city' => trim($student->get('postal_code') . ' ' . $student->get('city')),
            ];
        }
        if ($letter->salutation === 'family') {
            $p2 = $student->parent(2);
            $names = array_values(array_unique(array_filter([$p1['last_name'], $p2['last_name'] ?? ''])));
            return [
                'who' => 'both',
                'kind' => 'family',
                'first' => '',
                'last' => implode(' und ', $names),
                'street' => $p1['street'],
                'city' => trim($p1['postal_code'] . ' ' . $p1['city']),
            ];
        }
        return [
            'who' => 'p1',
            'kind' => $letter->salutation,
            'first' => $p1['first_name'],
            'last' => $p1['last_name'],
            'street' => $p1['street'],
            'city' => trim($p1['postal_code'] . ' ' . $p1['city']),
        ];
    }

    /** @param array{kind: string, first: string, last: string, street: string, city: string} $addressee */
    private static function special(
        string $what,
        Student $student,
        string $className,
        string $teacherName,
        string $teacherInitials,
        ProcedureLetter $letter,
        array $addressee,
        callable $textBlock,
        string $instruction,
        bool $nameFollows = false
    ): string {
        $kind = in_array($addressee['kind'], ['male', 'female', 'family'], true) ? $addressee['kind'] : 'neutral';
        $birth = $student->birthDate();
        if ($addressee['who'] === 'company') {
            // company name, then the trainer as "Herrn Probe" (DIN 5008; dropped without a trainer), the company's address;
            // "Sehr geehrter Herr Probe" only if the salutation is known (list, field or choice), else the neutral one
            $trainer = \SchoolAdministration\School\TrainerName::parse($addressee['last'], $student->get('c_contact_salutation'), (string) ($addressee['chosen'] ?? ''));
            $contact = $trainer->addressLine($textBlock('addr_male'), $textBlock('addr_female'));
            $neutral = trim(str_replace('{Ausbilder}', trim($addressee['last']), $textBlock('sal_company')));
            $value = match ($what) {
                'address_word' => (string) ($addressee['company'] ?? ''),
                'addressee_name' => $contact === '' ? '' : trim(str_replace('{Ausbilder}', $contact, $textBlock('addr_company_contact'))),
                'salutation' => $nameFollows ? $neutral : $trainer->salutation($textBlock('sal_male'), $textBlock('sal_female'), $neutral),
                default => null,
            };
            if ($value !== null) {
                return $value;
            }
        }
        return match ($what) {
            'address_word' => $textBlock('addr_' . $kind),
            // never half a salutation: without the name the neutral one for parents or for adults
            'salutation' => Salutation::fill($textBlock('sal_' . $kind), $kind, $addressee['first'], $addressee['last'], $textBlock($addressee['who'] === 'student' ? 'sal_noname' : 'sal_noname_parents'), $nameFollows),
            'reference' => implode('/', array_filter([$teacherInitials, trim($textBlock('reference_suffix'))], static fn(string $v): bool => $v !== '')),
            'addressee_name' => $kind === 'family' ? $addressee['last'] : trim($addressee['first'] . ' ' . $addressee['last']),
            'addressee_street' => $addressee['street'],
            'addressee_city' => $addressee['city'],
            'student_first' => $student->firstName(),
            'student_last' => $student->lastName(),
            'student_birth' => $birth !== null ? DateSwitch::format($birth, $instruction) : '',
            'class' => $className,
            'class_teacher' => $teacherName,
            'class_teacher_email' => (string) ($addressee['teacher_email'] ?? ''),
            'absences' => (new AbsenceDays($letter->absences, $letter->letterDay()))->text(),
            'partial' => (new AbsenceDays($letter->partial, $letter->letterDay()))->text(),
            'absent_since' => ($first = (new AbsenceDays($letter->absences, $letter->letterDay()))->ranges[0][0] ?? null) !== null ? DateSwitch::format($first, $instruction) : '',
            // words that depend on the student's gender ("Anrede" of the student in the list)
            'g_noun', 'g_noun_cap', 'g_er', 'g_er_cap', 'g_sein', 'g_seine', 'g_ihm', 'g_ihn' => $textBlock($what . '_' . match ($student->gender()) {
                Student::MALE => 'male',
                Student::FEMALE => 'female',
                default => 'neutral',
            }),
            default => '',
        };
    }

    /**
     * What the plugin proposes for a value entered in the letter (raw form):
     * next school day = the weekday of the last day of absence, next time
     * after the letter date (else a week after it); return by = two weeks
     * after the letter date. Everything else has no proposal.
     */
    public static function proposal(string $input, ProcedureLetter $letter): string
    {
        $day = $letter->letterDay();
        if ($input === 'return_by') {
            return $day->modify('+14 days')->format('Y-m-d');
        }
        if ($input === 'next_school_day') {
            $ranges = (new AbsenceDays($letter->absences, $day))->ranges;
            $last = $ranges !== [] ? $ranges[count($ranges) - 1][1] : null;
            if ($last === null || (int) $last->format('N') > 5) {
                return $day->modify('+7 days')->format('Y-m-d');
            }
            $next = $day->modify('+1 day');
            while ($next->format('N') !== $last->format('N')) {
                $next = $next->modify('+1 day');
            }
            return $next->format('Y-m-d');
        }
        return '';
    }

    /** The printed value of an entry: dates with the date switch of the field, text as entered. */
    public static function inputValue(FieldAssignment $a, string $raw, string $instruction): string
    {
        $raw = trim($raw);
        if ($a->isDateInput()) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
            return $date !== false ? DateSwitch::format($date, $instruction) : $raw;
        }
        return $raw;
    }

    /** Does the student list have this column (case and spaces ignored)? */
    public static function hasColumn(Student $student, string $header): bool
    {
        $key = FieldAssignment::key($header);
        foreach (array_keys($student->row) as $column) {
            if (FieldAssignment::key((string) $column) === $key) {
                return true;
            }
        }
        return false;
    }

    /** A column of the export with this header (case and spaces ignored). */
    private static function column(Student $student, string $header): string
    {
        $key = FieldAssignment::key($header);
        foreach ($student->row as $column => $value) {
            if (FieldAssignment::key((string) $column) === $key) {
                return trim((string) $value);
            }
        }
        return '';
    }

    /** "{Vorname}" and "{Nachname}" in a text block: the addressee's names. */
    private static function fill(string $text, array $addressee): string
    {
        return trim((string) preg_replace('/ {2,}/u', ' ', strtr($text, ['{Vorname}' => $addressee['first'], '{Nachname}' => $addressee['last']])));
    }
}
