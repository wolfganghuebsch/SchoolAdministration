<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use SchoolAdministration\Modules\Absent\Data\FieldAssignment;

/**
 * What fills a merge field of a "Gefährdung der Versetzung" template: a
 * value the module computes (special), the cross of a level, a text block,
 * a column of the class master data, or nothing. Suggestions come from the
 * field names (same normalising as Absentismus, FieldAssignment::key());
 * the administration can change every one.
 */
final class PrField
{
    public const SPECIAL = 'special';
    public const CROSS = 'cross';
    /** ☒ if the subject (param) has a level, e.g. «Kreuz_Fach_Deutsch» (prepared for BG, user decision 2026-12-16). */
    public const SUBJECT_CROSS = 'subject_cross';
    /** Field names starting with this are subject crosses; the rest is the subject. */
    public const SUBJECT_CROSS_PREFIX = 'Kreuz_Fach_';
    public const TEXT_BLOCK = 'text_block';
    public const COLUMN = 'column';
    public const NONE = 'none';

    /** Values the module computes, in the order offered. */
    public const SPECIALS = [
        'address_word', 'addressee_name', 'addressee_street', 'addressee_city', 'salutation', 'reference',
        'letter_date', 'conference_date', 'student_first', 'student_last', 'class', 'class_teacher',
        'level_code', 'level_name', 'subjects', 'track_name', 'combination',
    ];

    /** Field names (normalised) of the usual templates. */
    private const KNOWN = [
        'anrede1' => 'address_word', 'anrede' => 'address_word', 'empfaenger' => 'addressee_name',
        'strassehnr' => 'addressee_street', 'strasse' => 'addressee_street', 'plzort' => 'addressee_city',
        'anrede2' => 'salutation', 'briefanrede' => 'salutation', 'kuerzel' => 'reference', 'zeichen' => 'reference',
        'datum' => 'letter_date', 'briefdatum' => 'letter_date', 'konferenzdatum' => 'conference_date', 'konferenz' => 'conference_date',
        'vorname' => 'student_first', 'nachname' => 'student_last', 'klasse' => 'class',
        'namel' => 'class_teacher', 'klassenlehrer' => 'class_teacher', 'klassenlehrkraft' => 'class_teacher',
        // "die Gefährdungsstufe 3 gegeben ist": the number (code) of the level (user decision 2026-12-16)
        'gefaehrdungsstufe' => 'level_code', 'stufe' => 'level_code', 'stufenname' => 'level_name', 'faecher' => 'subjects',
        'bildungsgang' => 'track_name', 'kombination' => 'combination',
    ];

    public function __construct(public readonly string $kind, public readonly string $param = '')
    {
    }

    public static function decode(string $value): self
    {
        [$kind, $param] = array_pad(explode(':', $value, 2), 2, '');
        return in_array($kind, [self::SPECIAL, self::CROSS, self::SUBJECT_CROSS, self::TEXT_BLOCK, self::COLUMN, self::NONE], true)
            ? new self($kind, $param) : new self(self::NONE);
    }

    /** "Kreuz_Fach_T-LF4" -> "T-LF4"; null if the name is no subject cross. */
    public static function subjectOfField(string $name): ?string
    {
        $prefix = mb_strtolower(self::SUBJECT_CROSS_PREFIX);
        $rest = mb_substr($name, mb_strlen($prefix));
        return mb_strtolower(mb_substr($name, 0, mb_strlen($prefix))) === $prefix && trim($rest) !== '' ? $rest : null;
    }

    /** A merge field name has no spaces: "Beratung_und_Coaching" is the subject "Beratung und Coaching". */
    public static function sameSubject(string $fieldSubject, string $subject): bool
    {
        $norm = static fn(string $s): string => (string) preg_replace('/[\s_]+/u', '', mb_strtolower(trim($s)));
        return $norm($fieldSubject) === $norm($subject);
    }

    public function encode(): string
    {
        return $this->kind . ':' . $this->param;
    }

    /**
     * Suggested assignment per field name: a cross field of a level, a
     * known name, else the column of the same name.
     *
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @param list<RiskLevel> $levels
     * @return array<string, self>
     */
    public static function suggest(array $fields, array $levels): array
    {
        $crosses = [];
        foreach ($levels as $level) {
            if ($level->crossField !== '') {
                $crosses[FieldAssignment::key($level->crossField)] = $level->code;
            }
        }
        $result = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            if (isset($result[$name])) {
                continue;
            }
            $key = FieldAssignment::key($name);
            $result[$name] = match (true) {
                isset($crosses[$key]) => new self(self::CROSS, $crosses[$key]),
                self::subjectOfField($name) !== null => new self(self::SUBJECT_CROSS, (string) self::subjectOfField($name)),
                isset(self::KNOWN[$key]) => new self(self::SPECIAL, self::KNOWN[$key]),
                default => new self(self::COLUMN, $name),
            };
        }
        return $result;
    }
}
