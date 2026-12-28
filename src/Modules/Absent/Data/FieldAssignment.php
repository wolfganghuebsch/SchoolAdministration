<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

use SchoolAdministration\Letters\DateSwitch;

/**
 * What fills a merge field of a stage's template: the letter date, the date
 * of the letter of an earlier stage, a text block, a data column, a value
 * the module computes (special), or nothing. Suggestions come from the field
 * names and their order; the administration can change every one.
 */
final class FieldAssignment
{
    public const LETTER_DATE = 'letter_date';
    public const STAGE_DATE = 'stage_date';
    public const TEXT_BLOCK = 'text_block';
    public const COLUMN = 'column';
    public const SPECIAL = 'special';
    /** Entered on the letter page for this letter only (with a proposal where the plugin can make one). */
    public const INPUT = 'input';
    public const NONE = 'none';

    /** Kinds of values entered on the letter page, in the order offered. */
    public const INPUTS = ['next_school_day', 'return_by', 'date', 'text'];
    /** Inputs whose value is a date (stored as Y-m-d, printed with the date switch of the field). */
    public const DATE_INPUTS = ['next_school_day', 'return_by', 'date'];

    /** Values the module computes, in the order offered. */
    public const SPECIALS = [
        'address_word', 'salutation', 'reference', 'addressee_name', 'addressee_street', 'addressee_city',
        'student_first', 'student_last', 'student_birth', 'class', 'class_teacher', 'class_teacher_email', 'absences', 'absent_since',
        'g_noun', 'g_noun_cap', 'g_er', 'g_er_cap', 'g_sein', 'g_seine', 'g_ihm', 'g_ihn',
    ];

    /** Fixed field names for words that depend on the student's gender (to put into the Word templates). */
    public const GENDER_FIELDS = [
        'Schueler_in' => 'g_noun', 'Schueler_in_gross' => 'g_noun_cap', 'er_sie' => 'g_er', 'er_sie_gross' => 'g_er_cap',
        'sein_ihr' => 'g_sein', 'seine_ihre' => 'g_seine', 'ihm_ihr' => 'g_ihm', 'ihn_sie' => 'g_ihn',
    ];

    /** Field names (normalised, see key()) with their usual meaning in school templates. */
    private const KNOWN = [
        'anrede1' => 'address_word', 'anrede' => 'address_word', 'anrede2' => 'salutation', 'briefanrede' => 'salutation',
        'zei' => 'reference', 'zeichen' => 'reference', 'elternname' => 'addressee_name', 'empfaenger' => 'addressee_name',
        'strassehnr' => 'addressee_street', 'strasse' => 'addressee_street', 'plzort' => 'addressee_city',
        'vorname' => 'student_first', 'nachname' => 'student_last', 'gebdat' => 'student_birth', 'geburtsdatum' => 'student_birth',
        'klasse' => 'class', 'namel' => 'class_teacher', 'klassenlehrer' => 'class_teacher', 'klassenlehrkraft' => 'class_teacher',
        'emaill' => 'class_teacher_email', 'maill' => 'class_teacher_email', 'emailklassenlehrkraft' => 'class_teacher_email',
        'fehltage' => 'absences', 'fehltseit' => 'absent_since',
        'schuelerin' => 'g_noun', 'schueleringross' => 'g_noun_cap', 'ersie' => 'g_er', 'ersiegross' => 'g_er_cap',
        'seinihr' => 'g_sein', 'seineihre' => 'g_seine', 'ihmihr' => 'g_ihm', 'ihnsie' => 'g_ihn',
    ];

    /** Field names (normalised) of values that belong to one letter and are entered on the letter page. */
    private const KNOWN_INPUTS = [
        'naechsterschultag' => 'next_school_day', 'naechsterberufsschultag' => 'next_school_day',
        'rueckgabebis' => 'return_by', 'rueckgabe' => 'return_by',
        'vereinbarungdatum' => 'date', 'konferenzdatum' => 'date', 'datumkonferenz' => 'date',
    ];

    public function __construct(public readonly string $kind, public readonly string $param = '')
    {
    }

    public static function decode(string $value): self
    {
        [$kind, $param] = array_pad(explode(':', $value, 2), 2, '');
        return in_array($kind, [self::LETTER_DATE, self::STAGE_DATE, self::TEXT_BLOCK, self::COLUMN, self::SPECIAL, self::INPUT, self::NONE], true)
            ? new self($kind, $param) : new self(self::NONE);
    }

    public function encode(): string
    {
        return $this->kind . ':' . $this->param;
    }

    /** A letter date field: "Datum", "Datum2", "DATUM", "Dat1" … (not "Geb_Dat"). */
    public static function isDateName(string $name): bool
    {
        return (bool) preg_match('/^dat(um)?\d*$/i', self::key($name));
    }

    /**
     * Suggested assignment per field name for the stage at $position (1 = first).
     * The first date field is the letter date; later date fields are the
     * date of an earlier letter: the stage named by their digit, else stage 1.
     *
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields in document order
     * @return array<string, self> field name => assignment
     */
    public static function suggest(array $fields, int $position): array
    {
        $result = [];
        $firstDate = true;
        foreach ($fields as $field) {
            $name = $field['name'];
            if (isset($result[$name])) {
                continue;
            }
            if (self::isDateName($name)) {
                preg_match('/(\d+)$/', $name, $m);
                $digit = isset($m[1]) ? (int) $m[1] : 0;
                if ($firstDate || $position <= 1 || $digit >= $position) {
                    $result[$name] = new self(self::LETTER_DATE);
                } else {
                    $result[$name] = new self(self::STAGE_DATE, (string) ($digit > 0 ? $digit : 1));
                }
                $firstDate = false;
                continue;
            }
            $result[$name] = self::known($name) ?? new self(self::COLUMN, $name);
        }
        return $result;
    }

    /** The usual meaning of a field name (a computed value or one entered in the letter), null if unknown. */
    public static function known(string $name): ?self
    {
        $key = self::key($name);
        if (isset(self::KNOWN_INPUTS[$key])) {
            return new self(self::INPUT, self::KNOWN_INPUTS[$key]);
        }
        return isset(self::KNOWN[$key]) ? new self(self::SPECIAL, self::KNOWN[$key]) : null;
    }

    public function isDateInput(): bool
    {
        return $this->kind === self::INPUT && in_array($this->param, self::DATE_INPUTS, true);
    }

    /**
     * Notes for the field assignment (never errors): fields without a result
     * in the template, date switches that are read as dd.MM.yyyy, no field
     * for the absences.
     *
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @param array<string, self> $assignment
     * @return list<array{key: string, field: string}> language variable and field name
     */
    public static function hints(array $fields, array $assignment): array
    {
        $hints = [];
        $seen = [];
        foreach ($fields as $field) {
            if (isset($seen[$field['name']])) {
                continue;
            }
            $seen[$field['name']] = true;
            if (!$field['hasResult']) {
                $hints[] = ['key' => 'abs_hint_no_result', 'field' => $field['name']];
            }
            if (DateSwitch::hasSwitch($field['instruction']) && DateSwitch::picture($field['instruction']) === DateSwitch::DEFAULT
                && !str_contains($field['instruction'], DateSwitch::DEFAULT)) {
                $hints[] = ['key' => 'abs_hint_date_switch', 'field' => $field['name']];
            }
        }
        $absences = array_filter($assignment, static fn(self $a): bool => $a->kind === self::SPECIAL && $a->param === 'absences');
        if ($absences === []) {
            $hints[] = ['key' => 'abs_hint_no_absences', 'field' => ''];
        }
        return $hints;
    }

    /** Lower case, umlauts written out, without spaces, "_", "-" and ".". */
    public static function key(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return (string) preg_replace('/[\s_.\-]+/u', '', $name);
    }
}
