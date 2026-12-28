<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Schüler*innen › Lücken finden (user decision 2026-12-17): missing or
 * wrong values of the student records, with a suggestion where a safe one
 * exists (the rules of the trainer day check, for every group).
 *
 * Missing: a field counts only if it is filled for at least one other
 * record of the object (the school computer delivers it). Company fields
 * only for students with a company, parent fields only if the parent
 * exists (the address of parent 2 falls back to parent 1); mobile numbers
 * are never missing. A minor without parent 1: "Eltern fehlen".
 * Wrong: e-mail, postal code (5 digits), phone, names with digits or "@",
 * date of birth that is no date, numbers with decimals from a spreadsheet
 * ("152642199.000", suggestion trimmed).
 */
final class GapCheck
{
    public const GROUP_STUDENT = 'student';
    public const GROUP_PARENTS = 'parents';
    public const GROUP_COMPANY = 'company';

    public const MISSING = 'missing';
    public const WRONG = 'wrong';

    /** Item of the finding "Eltern fehlen". */
    public const NO_PARENTS = 'p1_last_name';

    /**
     * @param list<Student>              $students active students
     * @param array<string, string|null> $map      field => column
     * @param list<string>|null          $only     only these items (null = all, with "Eltern fehlen")
     * @param list<string>               $required items that are missing even if nobody has a value
     * @return list<array{student: int, item: string, group: string, kind: string, rule: string, value: string, suggestion: ?string, source: string}>
     */
    public static function findings(array $students, array $map, ?\DateTimeInterface $today = null, ?array $only = null, array $required = []): array
    {
        $today ??= new \DateTimeImmutable('today');
        $relevant = self::relevantItems($students, $map);
        $filled = self::filledCounts($students, $map, $relevant);
        $findings = [];
        foreach ($students as $s) {
            $items = $only === null ? $relevant[$s->id] : array_values(array_intersect($relevant[$s->id], $only));
            if (($only === null || in_array(self::NO_PARENTS, $only, true)) && $s->isMinorOn($today) === true && !in_array(self::NO_PARENTS, $items, true)) {
                $findings[] = self::finding($s->id, self::NO_PARENTS, self::MISSING, 'no_parents', '', null, '');
            }
            foreach ($items as $item) {
                $value = Record::value($s->row, $map, $item);
                if ($value === '') {
                    if (!in_array($item, $required, true) && (($filled[$item] ?? 0) === 0 || self::neverMissing($item))) {
                        continue;
                    }
                    [$suggestion, $source] = self::suggestMissing($s, $students, $map, $item);
                    $findings[] = self::finding($s->id, $item, self::MISSING, 'empty', '', $suggestion, $source);
                    continue;
                }
                $wrong = self::wrong($item, $value);
                if ($wrong !== null) {
                    $findings[] = self::finding($s->id, $item, self::WRONG, $wrong[0], $value, $wrong[1], '');
                }
            }
        }
        return $findings;
    }

    /**
     * How complete the data are: per item the records it applies to and
     * how many are filled, the least complete first.
     *
     * @param list<Student> $students
     * @return array<string, array{filled: int, total: int}> item => counts (only items filled at least once)
     */
    public static function statistics(array $students, array $map): array
    {
        $relevant = self::relevantItems($students, $map);
        $stats = [];
        foreach (self::allItems() as $item) {
            $total = 0;
            $filled = 0;
            foreach ($students as $s) {
                if (!in_array($item, $relevant[$s->id], true)) {
                    continue;
                }
                $total++;
                $filled += Record::value($s->row, $map, $item) !== '' ? 1 : 0;
            }
            if ($total > 0 && $filled > 0) {
                $stats[$item] = ['filled' => $filled, 'total' => $total];
            }
        }
        // the least complete first (stable: same share keeps the field order)
        $order = array_flip(array_keys($stats));
        uksort($stats, static fn(string $a, string $b): int
            => [$stats[$a]['filled'] / $stats[$a]['total'], $order[$a]] <=> [$stats[$b]['filled'] / $stats[$b]['total'], $order[$b]]);
        return $stats;
    }

    public static function groupOf(string $item): string
    {
        return match (true) {
            str_starts_with($item, 'p1_'), str_starts_with($item, 'p2_') => self::GROUP_PARENTS,
            str_starts_with($item, 'c_') => self::GROUP_COMPANY,
            default => self::GROUP_STUDENT,
        };
    }

    /** @return list<string> */
    public static function allItems(): array
    {
        return array_merge(Record::STUDENT, Record::parentFields(1), Record::parentFields(2), Record::COMPANY);
    }

    private static function neverMissing(string $item): bool
    {
        return str_ends_with($item, 'mobile');
    }

    /**
     * Items that apply to each student.
     *
     * @param list<Student> $students
     * @return array<int, list<string>>
     */
    private static function relevantItems(array $students, array $map): array
    {
        $result = [];
        foreach ($students as $s) {
            $items = Record::STUDENT;
            foreach ([1, 2] as $n) {
                if (Record::value($s->row, $map, 'p' . $n . '_last_name') !== '' || Record::value($s->row, $map, 'p' . $n . '_first_name') !== '') {
                    $fields = Record::parentFields($n);
                    if ($n === 2) {
                        // the address of parent 2 falls back to parent 1
                        $fields = array_values(array_diff($fields, ['p2_street', 'p2_postal_code', 'p2_city']));
                    }
                    $items = array_merge($items, $fields);
                }
            }
            if (Record::value($s->row, $map, 'c_name') !== '' || Record::value($s->row, $map, 'c_contact') !== '') {
                $items = array_merge($items, Record::COMPANY);
            }
            $result[$s->id] = $items;
        }
        return $result;
    }

    /** @return array<string, int> item => records with a value */
    private static function filledCounts(array $students, array $map, array $relevant): array
    {
        $filled = [];
        foreach ($students as $s) {
            foreach ($relevant[$s->id] as $item) {
                if (Record::value($s->row, $map, $item) !== '') {
                    $filled[$item] = ($filled[$item] ?? 0) + 1;
                }
            }
        }
        return $filled;
    }

    /**
     * A company field from the other trainees of the same company (only if
     * they all agree); the address of parent 1 from the student's own address.
     *
     * @param list<Student> $students
     * @return array{0: ?string, 1: string} suggestion and where it comes from (a student's name, '' = own address)
     */
    private static function suggestMissing(Student $s, array $students, array $map, string $item): array
    {
        if (self::groupOf($item) === self::GROUP_COMPANY) {
            $company = self::norm(Record::value($s->row, $map, 'c_name'));
            if ($company === '') {
                return [null, ''];
            }
            $values = [];
            $source = '';
            foreach ($students as $other) {
                if ($other->id === $s->id || self::norm(Record::value($other->row, $map, 'c_name')) !== $company) {
                    continue;
                }
                $value = Record::value($other->row, $map, $item);
                if ($value !== '') {
                    $values[$value] = true;
                    $source = $source !== '' ? $source : trim($other->firstName() . ' ' . $other->lastName());
                }
            }
            return count($values) === 1 ? [(string) array_key_first($values), $source] : [null, ''];
        }
        if (in_array($item, ['p1_street', 'p1_postal_code', 'p1_city'], true)) {
            $own = Record::value($s->row, $map, substr($item, 3));
            return $own !== '' ? [$own, ''] : [null, ''];
        }
        return [null, ''];
    }

    /** @return array{0: string, 1: ?string}|null rule and suggestion if the value is wrong */
    public static function wrong(string $item, string $value): ?array
    {
        $field = preg_replace('/^(p[12]|c)_/', '', $item);
        if ($field === 'email') {
            if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                return null;
            }
            $clean = (string) preg_replace('/^mailto:/i', '', (string) preg_replace('/\s+/u', '', $value));
            return ['email', filter_var($clean, FILTER_VALIDATE_EMAIL) !== false ? $clean : null];
        }
        // numbers from a spreadsheet with decimals ("152642199.000"): trimmed
        if (in_array($field, ['postal_code', 'phone', 'mobile'], true) && preg_match('/^(\d+)[.,]0+$/', $value, $m) === 1) {
            $clean = $m[1];
            if ($field === 'postal_code') {
                $clean = strlen($clean) === 4 ? '0' . $clean : $clean;
                $clean = strlen($clean) === 5 ? $clean : null;
            } elseif ($clean[0] !== '0') {
                // the spreadsheet dropped the leading 0 too
                $clean = '0' . $clean;
            }
            return ['decimals', $clean];
        }
        if ($field === 'postal_code') {
            if (preg_match('/^\d{5}$/', $value) === 1) {
                return null;
            }
            return ['postal_code', preg_match('/^\d{4}$/', $value) === 1 ? '0' . $value : null];
        }
        if ($field === 'phone' || $field === 'mobile') {
            if (preg_match('/[^0-9 +\/()\-]/', $value) === 1) {
                return ['phone', null];
            }
            if (preg_match('/^[1-9]\d{4,}$/', $value) === 1) {
                // the spreadsheet dropped the leading 0
                return ['phone_zero', '0' . $value];
            }
            return null;
        }
        if (in_array($field, ['last_name', 'first_name'], true) && $item !== 'c_name') {
            return preg_match('/[0-9@]/', $value) === 1 ? ['name', null] : null;
        }
        if ($item === 'c_contact') {
            return preg_match('/@|\d{3,}/', $value) === 1 ? ['name', null] : null;
        }
        if ($item === 'birth_date') {
            return Student::parseDate($value) === null ? ['date', null] : null;
        }
        return null;
    }

    private static function finding(int $student, string $item, string $kind, string $rule, string $value, ?string $suggestion, string $source): array
    {
        return [
            'student' => $student,
            'item' => $item,
            'group' => self::groupOf($item),
            'kind' => $kind,
            'rule' => $rule,
            'value' => $value,
            'suggestion' => $suggestion,
            'source' => $source,
        ];
    }

    private static function norm(string $value): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($value)));
    }
}
