<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * A student of a class: the row of the export (column => value) read
 * through the column mapping of the class.
 */
final class Student
{
    public const MALE = 'male';
    public const FEMALE = 'female';
    public const UNKNOWN = 'unknown';

    /**
     * @param array<string, string>      $row column => value
     * @param array<string, string|null> $map field => column
     */
    public function __construct(
        public readonly int $id,
        public readonly string $key,
        public readonly array $row,
        private readonly array $map,
        public readonly bool $present = true,
        /** Set by the teacher when the file has no birth date (null: not set). */
        public readonly ?bool $adultChoice = null
    ) {
    }

    public function get(string $field): string
    {
        $column = $this->map[$field] ?? null;
        return $column !== null ? trim((string) ($this->row[$column] ?? '')) : '';
    }

    public function lastName(): string
    {
        return $this->get('last_name');
    }

    public function firstName(): string
    {
        return $this->get('first_name');
    }

    /** From "Anrede"/"Geschlecht": Herr/m/männlich → male, Frau/w/weiblich → female, else unknown (neutral). */
    public function gender(): string
    {
        return self::genderOf($this->get('salutation'));
    }

    public static function genderOf(string $value): string
    {
        $v = mb_strtolower(trim($value));
        return match (true) {
            in_array($v, ['herr', 'hr', 'hr.', 'm', 'männlich', 'maennlich', 'male', 'mr', 'mr.'], true) => self::MALE,
            in_array($v, ['frau', 'fr', 'fr.', 'w', 'weiblich', 'f', 'female', 'mrs', 'ms', 'mrs.', 'ms.'], true) => self::FEMALE,
            default => self::UNKNOWN,
        };
    }

    public function birthDate(): ?\DateTimeImmutable
    {
        return self::parseDate($this->get('birth_date'));
    }

    /** Age in full years on a day; null without a readable birth date. */
    public function ageOn(\DateTimeInterface $day): ?int
    {
        $birth = $this->birthDate();
        return $birth === null ? null : $birth->diff(\DateTimeImmutable::createFromInterface($day))->y;
    }

    /** Minor on that day; without a readable birth date the teacher's choice, else null. */
    public function isMinorOn(\DateTimeInterface $day): ?bool
    {
        $age = $this->ageOn($day);
        if ($age === null) {
            return $this->adultChoice === null ? null : !$this->adultChoice;
        }
        return $age < 18;
    }

    /**
     * A parent (1 or 2) with the address of parent 1 if the own one is
     * incomplete; null if the parent has no name.
     *
     * @return array{last_name: string, first_name: string, street: string, postal_code: string, city: string, phone: string, mobile: string}|null
     */
    public function parent(int $n): ?array
    {
        $p = 'p' . $n . '_';
        $last = $this->get($p . 'last_name');
        $first = $this->get($p . 'first_name');
        if ($last === '' && $first === '') {
            return null;
        }
        $street = $this->get($p . 'street');
        $postal = $this->get($p . 'postal_code');
        $city = $this->get($p . 'city');
        if ($n > 1 && ($street === '' || $postal === '' || $city === '')) {
            $street = $this->get('p1_street');
            $postal = $this->get('p1_postal_code');
            $city = $this->get('p1_city');
        }
        return [
            'last_name' => $last,
            'first_name' => $first,
            'street' => $street,
            'postal_code' => $postal,
            'city' => $city,
            'phone' => $this->get($p . 'phone'),
            'mobile' => $this->get($p . 'mobile'),
            'email' => $this->get($p . 'email'),
        ];
    }

    /** Month names in dates written by a spreadsheet ("15-Aug-08", "15. August 2008"). */
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'mär' => 3, 'mrz' => 3, 'apr' => 4, 'may' => 5, 'mai' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'dec' => 12, 'dez' => 12];

    /**
     * Every form a date has in an imported list: dd.mm.yyyy, d.m.yy,
     * yyyy-mm-dd, an Excel day number, with a time behind it, and the forms
     * the spreadsheet library writes. The usual date format of Excel
     * (number 14) shows 15.08.2008 in a German Excel, but the library reads
     * it as "8/15/2008": with slashes the month comes first, unless that
     * cannot be a month.
     */
    public static function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // a time behind the date does not matter
        $value = (string) preg_replace('/[T ]\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?( ?[AP]M)?Z?$/i', '', $value);
        if (preg_match('/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{2}|\d{4})$/', $value, $m)) {
            return self::date((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        if (preg_match('#^(\d{1,2})([/-])(\d{1,2})\2(\d{2}|\d{4})$#', $value, $m)) {
            return self::date((int) $m[4], (int) $m[1], (int) $m[3]) ?? self::date((int) $m[4], (int) $m[3], (int) $m[1]);
        }
        if (preg_match('/^(?:\p{L}+, )?(\d{1,2})\.?[ -](\p{L}{3,})\.?[ -](\d{2}|\d{4})$/u', $value, $m)) {
            return self::date((int) $m[3], self::MONTHS[mb_strtolower(mb_substr($m[2], 0, 3))] ?? 0, (int) $m[1]);
        }
        if (preg_match('/^(?:\p{L}+, )?(\p{L}{3,}) (\d{1,2}), (\d{4})$/u', $value, $m)) {
            return self::date((int) $m[3], self::MONTHS[mb_strtolower(mb_substr($m[1], 0, 3))] ?? 0, (int) $m[2]);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? new \DateTimeImmutable($m[1] . '-' . $m[2] . '-' . $m[3]) : null;
        }
        if (preg_match('/^\d{4,5}$/', $value)) {
            // Excel day number (1900 system)
            return (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $value . ' days');
        }
        return null;
    }

    /** Two digits: a year in the future is one of the last century. */
    private static function date(int $year, int $month, int $day): ?\DateTimeImmutable
    {
        if ($year < 100) {
            $year += $year > (int) date('y') ? 1900 : 2000;
        }
        return checkdate($month, $day, $year) ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)) : null;
    }

    /**
     * Key of a student: the number column if mapped and filled, else a hash
     * of last name, first name and birth date.
     *
     * @param array<string, string>      $row
     * @param array<string, string|null> $map
     */
    public static function keyOf(array $row, array $map): string
    {
        // values added by hand ("@field") never count: adding a birth date later must not make a new student
        $value = static fn(string $field): string => ($map[$field] ?? null) !== null && !str_starts_with((string) $map[$field], ImportProfile::MANUAL)
            ? trim((string) ($row[$map[$field]] ?? '')) : '';
        $nr = $value('key');
        if ($nr !== '') {
            return 'nr:' . mb_substr($nr, 0, 100);
        }
        return 'h:' . sha1(mb_strtolower($value('last_name') . '|' . $value('first_name') . '|' . $value('birth_date')));
    }
}
