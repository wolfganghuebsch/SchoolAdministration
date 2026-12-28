<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Modules\Absent\Data\FieldAssignment;

/**
 * Plain words for a merge field: the part of the letter it belongs to
 * (group), what it is (label) and where its value comes from (source).
 * Returns language variables (with arguments); the GUI translates them.
 */
final class FieldInfo
{
    public const GROUPS = ['recipient', 'letter', 'student', 'absence', 'school', 'other'];

    private const SPECIAL_GROUPS = [
        'address_word' => 'recipient', 'addressee_name' => 'recipient', 'addressee_street' => 'recipient', 'addressee_city' => 'recipient',
        'salutation' => 'letter', 'reference' => 'letter',
        'student_first' => 'student', 'student_last' => 'student', 'student_birth' => 'student', 'class' => 'student',
        'absences' => 'absence', 'partial' => 'absence', 'absent_since' => 'absence',
        'class_teacher' => 'school', 'class_teacher_email' => 'school',
        'g_noun' => 'student', 'g_noun_cap' => 'student', 'g_er' => 'student', 'g_er_cap' => 'student',
        'g_sein' => 'student', 'g_seine' => 'student', 'g_ihm' => 'student', 'g_ihn' => 'student',
    ];

    public static function group(FieldAssignment $a): string
    {
        return match ($a->kind) {
            FieldAssignment::LETTER_DATE, FieldAssignment::STAGE_DATE, FieldAssignment::TEXT_BLOCK => 'letter',
            FieldAssignment::SPECIAL => self::SPECIAL_GROUPS[$a->param] ?? 'other',
            FieldAssignment::COLUMN => 'student',
            FieldAssignment::INPUT => 'letter',
            default => 'other',
        };
    }

    /** @param callable(string): string $txt */
    public static function label(FieldAssignment $a, callable $txt): string
    {
        return match ($a->kind) {
            FieldAssignment::LETTER_DATE => $txt('abs_assign_letter_date'),
            FieldAssignment::STAGE_DATE => sprintf($txt('abs_assign_stage_date_short'), (int) $a->param),
            FieldAssignment::SPECIAL => $txt('abs_special_' . $a->param),
            FieldAssignment::TEXT_BLOCK => $txt('abs_tb_title_' . $a->param),
            FieldAssignment::COLUMN => sprintf($txt('abs_fi_column'), $a->param),
            FieldAssignment::INPUT => $txt('abs_input_' . $a->param),
            default => $txt('abs_fi_none'),
        };
    }

    /**
     * @param string $who p1 / both / student / company: who gets the letter
     * @param callable(string): string $txt
     */
    public static function source(FieldAssignment $a, string $who, callable $txt): string
    {
        $key = match ($a->kind) {
            FieldAssignment::LETTER_DATE => 'abs_src_letter',
            FieldAssignment::STAGE_DATE => 'abs_src_case',
            FieldAssignment::TEXT_BLOCK => 'abs_src_textblock',
            FieldAssignment::COLUMN => 'abs_src_list',
            FieldAssignment::INPUT => 'abs_src_input',
            FieldAssignment::SPECIAL => match ($a->param) {
                'address_word', 'salutation' => $who === 'company' ? 'abs_src_company' : 'abs_src_salutation',
                'reference' => 'abs_src_reference',
                'addressee_name', 'addressee_street', 'addressee_city' => match ($who) {
                    'company' => 'abs_src_company',
                    'both' => 'abs_src_family',
                    'student' => 'abs_src_student',
                    default => 'abs_src_parent1',
                },
                'student_first', 'student_last', 'student_birth' => 'abs_src_list',
                'class' => 'abs_src_class',
                'class_teacher' => 'abs_src_teacher',
                'class_teacher_email' => 'abs_src_teacher_email',
                'g_noun', 'g_noun_cap', 'g_er', 'g_er_cap', 'g_sein', 'g_seine', 'g_ihm', 'g_ihn' => 'abs_src_gender',
                'absences', 'partial', 'absent_since' => 'abs_src_letter',
                default => 'abs_src_later',
            },
            default => 'abs_src_none',
        };
        return $txt($key);
    }

    /**
     * Rows sorted by group (order of GROUPS), inside a group in document order.
     *
     * @template T of array{assignment: FieldAssignment}
     * @param list<T> $rows
     * @return array<string, array<int, T>> group => original index => row
     */
    public static function byGroup(array $rows): array
    {
        $result = array_fill_keys(self::GROUPS, []);
        foreach ($rows as $i => $row) {
            $result[self::group($row['assignment'])][$i] = $row;
        }
        return array_filter($result);
    }

    /**
     * A value in the preview: highlighted, with "what · from where" as
     * tooltip; an empty value as red "what: missing" (only here, the letter stays empty).
     *
     * @param array{assignment: FieldAssignment, name: string} $row
     * @param callable(string): string $txt
     */
    public static function mark(array $row, string $escapedValue, string $who, callable $txt): string
    {
        $label = self::label($row['assignment'], $txt);
        $title = htmlspecialchars($label . ' · ' . self::source($row['assignment'], $who, $txt) . ' · ' . sprintf($txt('abs_fi_word_field'), $row['name']), ENT_QUOTES, 'UTF-8');
        if (trim($escapedValue) === '') {
            return '<mark title="' . $title . '" style="background:#f8d7da">' . htmlspecialchars(sprintf($txt('abs_fi_missing'), $label), ENT_QUOTES, 'UTF-8') . '</mark>';
        }
        return '<mark title="' . $title . '">' . $escapedValue . '</mark>';
    }

    /** The preview in a frame like a sheet of paper. */
    public static function frame(string $html): string
    {
        return '<div style="border:1px solid #ccc;padding:1.5em 2em;max-width:50em;background:#fff;margin-bottom:1em">' . $html . '</div>';
    }
}
