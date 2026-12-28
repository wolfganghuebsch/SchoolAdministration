<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Letters\DateSwitch;
use SchoolAdministration\Letters\Salutation;
use SchoolAdministration\Letters\WritingHints;
use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * A free letter of the class teacher to a company or a parent (user
 * decision 2026-12-27): the plugin fills letterhead, address, date,
 * salutation and signature, the teacher writes subject and text in Word.
 * The merge fields have the same names as in the other letters.
 */
final class FreeLetter
{
    public const COMPANY = 'c';
    public const PARENT = 'p';

    /** Field names (normalised, FieldAssignment::key()) only the free letter fills itself. */
    private const SUBJECT_FIELDS = ['betreff'];
    private const EMAIL_FIELDS = ['emaill', 'emaillehrkraft', 'emailklassenlehrkraft'];
    /** Usual fields that have a meaning in a letter without absences. */
    private const SPECIALS = [
        'address_word', 'salutation', 'reference', 'addressee_name', 'addressee_street', 'addressee_city',
        'student_first', 'student_last', 'student_birth', 'class', 'class_teacher',
    ];

    /**
     * The salutation comes from the list or the choice in "Betriebe"; without
     * one it stays neutral, nothing is guessed.
     *
     * @param list<Student> $students trainees of the company
     * @param callable(string): string $text text block by key
     * @return array<string, string> FieldAssignment special => value
     */
    public static function company(array $students, TrainerName $trainer, callable $text): array
    {
        $first = static function (string $field) use ($students): string {
            foreach ($students as $s) {
                if ($s->get($field) !== '') {
                    return $s->get($field);
                }
            }
            return '';
        };
        $contact = $trainer->addressLine($text('addr_male'), $text('addr_female'));
        // street, postal code and town of the same record: never mixed from two
        $home = null;
        foreach ($students as $s) {
            if ($s->get('c_street') !== '' && $s->get('c_city') !== '') {
                $home = $s;
                break;
            }
        }
        $get = static fn(string $field): string => $home !== null ? $home->get($field) : $first($field);
        $neutral = trim(str_replace('{Ausbilder}', $trainer->name(), $text('sal_company')));
        return [
            'address_word' => $first('c_name'),
            'addressee_name' => $contact === '' ? '' : trim(str_replace('{Ausbilder}', $contact, $text('addr_company_contact'))),
            'addressee_street' => $get('c_street'),
            'addressee_city' => trim($get('c_postal_code') . ' ' . $get('c_city')),
            'salutation' => $trainer->clear && $trainer->last !== '' && !$trainer->isOpen()
                ? $trainer->salutation($text('sal_male'), $text('sal_female'), $neutral) : $neutral,
        ] + (count($students) === 1 ? self::student($students[0]) : []);
    }

    /**
     * The list has no salutation of the parents: always neutral.
     *
     * @param callable(string): string $text
     * @return array<string, string> FieldAssignment special => value
     */
    public static function parent(Student $student, int $n, callable $text): array
    {
        $parent = $student->parent($n);
        return [
            'address_word' => '',
            'addressee_name' => trim(($parent['first_name'] ?? '') . ' ' . ($parent['last_name'] ?? '')),
            'addressee_street' => $parent['street'] ?? '',
            'addressee_city' => trim(($parent['postal_code'] ?? '') . ' ' . ($parent['city'] ?? '')),
            'salutation' => trim($text('sal_noname_parents')),
        ] + self::student($student);
    }

    /**
     * To the adult student (full-time class), with the salutation of the list.
     *
     * @param callable(string): string $text
     * @return array<string, string> FieldAssignment special => value
     */
    public static function adult(Student $student, callable $text): array
    {
        $gender = $student->gender();
        $kind = in_array($gender, [Student::FEMALE, Student::MALE], true) ? $gender : 'neutral';
        return [
            'address_word' => trim($text('addr_' . $kind)),
            'addressee_name' => trim($student->firstName() . ' ' . $student->lastName()),
            'addressee_street' => $student->get('street'),
            'addressee_city' => trim($student->get('postal_code') . ' ' . $student->get('city')),
            'salutation' => Salutation::fill($text('sal_' . $kind), $kind, $student->firstName(), $student->lastName(), $text('sal_noname')),
        ] + self::student($student);
    }

    /**
     * Value of every merge field of the template; a field that has no
     * meaning here stays empty. Subject and text are written in Word:
     * WritingHints::insert() turns their marks into grey hints.
     *
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @param array<string, string> $values company() or parent() with class, class_teacher and reference
     * @return array<string, string> field name => value
     */
    public static function fill(array $fields, array $values, string $email, \DateTimeImmutable $day): array
    {
        $result = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            $birth = $values['student_birth'] ?? '';
            $result[$name] ??= match (self::meaning($name)) {
                'date' => DateSwitch::format($day, $field['instruction']),
                'subject' => WritingHints::SUBJECT,
                'salutation' => ($values['salutation'] ?? '') . WritingHints::BODY,
                'email' => trim($email),
                'student_birth' => ($d = Student::parseDate($birth)) !== null ? DateSwitch::format($d, $field['instruction']) : $birth,
                null => '',
                default => $values[self::meaning($name)] ?? '',
            };
        }
        return $result;
    }

    /** Does the template print this ("reference", "email" …)? */
    public static function prints(array $fields, string $meaning): bool
    {
        foreach ($fields as $field) {
            if (self::meaning($field['name']) === $meaning) {
                return true;
            }
        }
        return false;
    }

    /** Merge fields that stay empty in a free letter. @return list<string> */
    public static function unknown(array $fields): array
    {
        return array_values(array_unique(array_filter(
            array_column($fields, 'name'),
            static fn(string $name): bool => self::meaning($name) === null
        )));
    }

    private static function meaning(string $name): ?string
    {
        $key = FieldAssignment::key($name);
        if (in_array($key, self::SUBJECT_FIELDS, true)) {
            return 'subject';
        }
        if (in_array($key, self::EMAIL_FIELDS, true)) {
            return 'email';
        }
        if (FieldAssignment::isDateName($name)) {
            return 'date';
        }
        $known = FieldAssignment::known($name);
        return $known !== null && $known->kind === FieldAssignment::SPECIAL && in_array($known->param, self::SPECIALS, true) ? $known->param : null;
    }

    /** @return array<string, string> */
    private static function student(Student $s): array
    {
        return [
            'student_first' => $s->firstName(),
            'student_last' => $s->lastName(),
            'student_birth' => $s->get('birth_date'),
        ];
    }
}
