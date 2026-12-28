<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use SchoolAdministration\Letters\Salutation;
use SchoolAdministration\Letters\DateSwitch;
use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Values of the merge fields of one letter "Gefährdung der Versetzung",
 * following the field assignment of the education programme. The
 * recipient is fixed by the age on the letter date (user decision
 * 2026-12-16): a minor's parent 1 (ErzBer1), an adult the student;
 * without a birth date the teacher's choice. A correction of the teacher
 * wins over the computed value.
 */
final class PrLetterValues
{
    public const MINOR = PrTemplateRepository::MINOR;
    public const ADULT = PrTemplateRepository::ADULT;

    /** Salutations the teacher may choose; '' = automatic (adults: from "Anrede" of the student, else neutral). */
    public const SALUTATIONS = ['', 'neutral', 'female', 'male', 'family'];

    /** Template group by the age on the letter date, null if unknown (no birth date, no choice). */
    public static function group(Student $student, \DateTimeImmutable $letterDay): ?string
    {
        $minor = $student->isMinorOn($letterDay);
        return $minor === null ? null : ($minor ? self::MINOR : self::ADULT);
    }

    /**
     * @return array{who: string, kind: string, first: string, last: string, street: string, city: string}
     */
    public static function addressee(Student $student, string $group, string $salutation): array
    {
        $p1 = $student->parent(1);
        if ($group === self::ADULT || $p1 === null) {
            $auto = match ($student->gender()) {
                Student::MALE => 'male',
                Student::FEMALE => 'female',
                default => 'neutral',
            };
            return [
                'who' => 'student',
                'kind' => in_array($salutation, ['neutral', 'female', 'male'], true) ? $salutation : $auto,
                'first' => $student->firstName(),
                'last' => $student->lastName(),
                'street' => $student->get('street'),
                'city' => trim($student->get('postal_code') . ' ' . $student->get('city')),
            ];
        }
        if ($salutation === 'family') {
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
            'kind' => in_array($salutation, ['female', 'male'], true) ? $salutation : 'neutral',
            'first' => $p1['first_name'],
            'last' => $p1['last_name'],
            'street' => $p1['street'],
            'city' => trim($p1['postal_code'] . ' ' . $p1['city']),
        ];
    }

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields template fields in document order
     * @param array<string, PrField> $assignment field name => assignment
     * @param array{class: string, teacher: string, initials: string, letter: \DateTimeImmutable, conference: ?\DateTimeImmutable,
     *              track: string, combination: string, subjects: list<string>, codes: array<string, string>, levels: list<RiskLevel>} $ctx
     * @param callable(string): string $textBlock text block by key
     * @param array<string, string> $corrections field name => value
     * @return list<array{name: string, value: string, computed: string, assignment: PrField, corrected: bool}>
     */
    public static function compute(array $fields, array $assignment, Student $student, string $group, string $salutation, array $ctx, callable $textBlock, array $corrections, array $following = []): array
    {
        $addressee = self::addressee($student, $group, $salutation);
        $kind = $addressee['kind'];
        $highest = RiskCalc::studentLevel($ctx['codes'], $ctx['subjects'], $ctx['levels']);
        $rows = [];
        $seen = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $a = $assignment[$name] ?? new PrField(PrField::NONE);
            $instruction = $field['instruction'];
            $value = match ($a->kind) {
                // only the cross of the highest level is checked
                PrField::CROSS => $textBlock($highest !== null && RiskLevel::norm($highest->code) === RiskLevel::norm($a->param) ? 'cross_on' : 'cross_off'),
                PrField::SUBJECT_CROSS => $textBlock(self::subjectAtRisk($a->param, $ctx['subjects'], $ctx['codes'], $ctx['levels']) ? 'cross_on' : 'cross_off'),
                PrField::TEXT_BLOCK => self::fill($textBlock($a->param), $addressee),
                PrField::COLUMN => self::column($student, $a->param !== '' ? $a->param : $name),
                PrField::SPECIAL => match ($a->param) {
                    'address_word' => $textBlock('addr_' . $kind),
                    // never half a salutation: without the name the neutral one for parents or for adults
                    'salutation' => Salutation::fill($textBlock('sal_' . $kind), $kind, $addressee['first'], $addressee['last'], $textBlock($addressee['who'] === 'student' ? 'sal_noname' : 'sal_noname_parents'), Salutation::isNameField($following[$name] ?? '')),
                    'reference' => implode('/', array_filter([$ctx['initials'], trim($textBlock('reference_suffix'))], static fn(string $v): bool => $v !== '')),
                    'addressee_name' => $kind === 'family' ? $addressee['last'] : trim($addressee['first'] . ' ' . $addressee['last']),
                    'addressee_street' => $addressee['street'],
                    'addressee_city' => $addressee['city'],
                    'letter_date' => DateSwitch::format($ctx['letter'], $instruction),
                    'conference_date' => $ctx['conference'] !== null ? DateSwitch::format($ctx['conference'], $instruction) : '',
                    'student_first' => $student->firstName(),
                    'student_last' => $student->lastName(),
                    'class' => $ctx['class'],
                    'class_teacher' => $ctx['teacher'],
                    'level_code' => $highest?->code ?? '',
                    'level_name' => $highest?->name ?? '',
                    'subjects' => RiskCalc::subjectsText($ctx['subjects'], $ctx['codes'], $ctx['levels'], $textBlock('subjects_and')),
                    'track_name' => $ctx['track'],
                    'combination' => $ctx['combination'],
                    default => '',
                },
                default => '',
            };
            $corrected = array_key_exists($name, $corrections) && $corrections[$name] !== $value;
            $rows[] = [
                'name' => $name,
                'value' => $corrected ? $corrections[$name] : $value,
                'computed' => $value,
                'assignment' => $a,
                'corrected' => $corrected,
            ];
        }
        return $rows;
    }

    /**
     * Whether the subject of a subject cross is crossed.
     *
     * @param list<string> $subjects
     * @param array<string, string> $codes
     * @param list<RiskLevel> $levels
     */
    private static function subjectAtRisk(string $fieldSubject, array $subjects, array $codes, array $levels): bool
    {
        foreach (RiskCalc::crossed($codes, $subjects, $levels) as $subject) {
            if (PrField::sameSubject($fieldSubject, $subject)) {
                return true;
            }
        }
        return false;
    }

    /** A column of the class master data with this header (case and spaces ignored). */
    private static function column(Student $student, string $header): string
    {
        $key = FieldAssignment::key($header);
        foreach ($student->row as $column => $value) {
            if (!str_starts_with((string) $column, '@') && FieldAssignment::key((string) $column) === $key) {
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
