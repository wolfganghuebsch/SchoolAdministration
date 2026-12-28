<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Import\FieldMapping;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Import\Table;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\School\ClassData;

/**
 * Trainer day from the student data (user decision 2026-12-17, step D):
 * every day takes all active students of the object (tab "Schüler*innen")
 * as ONE data source of origin "school", written anew before every page
 * when the data changed (never on a locked day: it keeps the state it was
 * sent with). The columns and their roles are fixed, so letters, accounts
 * and bookings work as with a file. A day that still has a list of the old
 * upload (other origin) keeps it and never takes the students (user
 * decision 2026-12-24). Other classes that agreed (DayClasses) add their
 * students (user decision 2026-12-26). A day for parents (Audience, user
 * decision 2026-12-27) has the parents in the place of the company: one
 * invitation per family, with the address of the first parent.
 */
final class SchoolSource
{
    public const ORIGIN = 'school';

    /** Column "one letter per trainer": company and trainer together. */
    public const LETTER_TO = 'Brief an';
    public const COMPANY = 'Betrieb';
    public const PARENTS = 'Eltern';

    /** column => [field of the student data (or special), role] */
    private const COLUMNS = [
        'Nachname' => ['last_name', F::TRAINEE_LAST_NAME],
        'Vorname' => ['first_name', F::TRAINEE_FIRST_NAME],
        'Klasse' => ['class', F::TRAINEE_CLASS],
        'Schülernummer' => ['key', null],
        self::COMPANY => ['c_name', F::COMPANY],
        'Ausbilder' => ['c_contact', F::TRAINER_LAST_NAME],
        'Straße' => ['c_street', F::STREET],
        'PLZ' => ['c_postal_code', F::POSTAL_CODE],
        'Ort' => ['c_city', F::CITY],
        'Telefon' => ['c_phone', F::TRAINER_PHONE],
        'E-Mail' => ['c_email', F::TRAINER_EMAIL],
        self::LETTER_TO => ['@letter_to', null],
    ];

    /** The same for a day for parents: their names have the role of the company, there is no contact person. */
    private const PARENT_COLUMNS = [
        'Nachname' => ['last_name', F::TRAINEE_LAST_NAME],
        'Vorname' => ['first_name', F::TRAINEE_FIRST_NAME],
        'Klasse' => ['class', F::TRAINEE_CLASS],
        'Schülernummer' => ['key', null],
        self::PARENTS => ['@names', F::COMPANY],
        'Elternteil 1' => ['@parent1', null],
        'Elternteil 2' => ['@parent2', null],
        'Straße' => ['@street', F::STREET],
        'PLZ' => ['@postal_code', F::POSTAL_CODE],
        'Ort' => ['@city', F::CITY],
        'Telefon' => ['@phone', F::TRAINER_PHONE],
        'E-Mail' => ['@email', F::TRAINER_EMAIL],
        self::LETTER_TO => ['@family', null],
    ];

    /** Column of the parents => field of the student data where it is corrected. */
    private const PARENT_FIELDS = [
        'Nachname' => 'last_name', 'Vorname' => 'first_name', 'Klasse' => 'class',
        self::PARENTS => 'p1_last_name', 'Elternteil 1' => 'p1_last_name',
        'Straße' => 'p1_street', 'PLZ' => 'p1_postal_code', 'Ort' => 'p1_city', 'Telefon' => 'p1_phone', 'E-Mail' => 'p1_email',
    ];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @param list<string> $origins origins of the sources of a day */
    public static function takesStudents(array $origins): bool
    {
        return array_diff($origins, [self::ORIGIN]) === [];
    }

    /** The day takes the students of the object; false: it keeps its list of the old upload. */
    public function isSchoolDay(int $entryId): bool
    {
        return self::takesStudents(array_map(
            static fn(Source $s): string => $s->origin,
            (new SourceRepository($this->db))->getByEntry($entryId)
        ));
    }

    public function source(int $entryId): ?Source
    {
        foreach ((new SourceRepository($this->db))->getByEntry($entryId) as $source) {
            if ($source->origin === self::ORIGIN) {
                return $source;
            }
        }
        return null;
    }

    /** Field of the student data behind a column of the day, null: none that can be corrected. */
    public static function fieldOf(string $column, string $audience = Audience::COMPANIES): ?string
    {
        if (Audience::isParents($audience)) {
            return self::PARENT_FIELDS[$column] ?? null;
        }
        $field = self::COLUMNS[$column][0] ?? null;
        return in_array($field, [null, 'key', '@letter_to'], true) ? null : $field;
    }

    /** @return list<string> */
    public static function header(string $audience = Audience::COMPANIES): array
    {
        return array_keys(self::columns($audience));
    }

    /** @return array<string, array{0: string, 1: ?F}> */
    private static function columns(string $audience): array
    {
        return Audience::isParents($audience) ? self::PARENT_COLUMNS : self::COLUMNS;
    }

    /**
     * The rows of the students (sorted by name).
     *
     * @param list<Student> $students
     * @param array<int, string> $classes spl_object_id => class, used where the record names none (several classes)
     */
    public static function table(array $students, array $classes = [], string $audience = Audience::COMPANIES): Table
    {
        usort($students, static fn(Student $a, Student $b): int => strnatcasecmp($a->lastName() . ' ' . $a->firstName(), $b->lastName() . ' ' . $b->firstName()));
        $rows = [];
        foreach ($students as $s) {
            $row = [];
            $contact = Audience::isParents($audience) ? self::family($s) : ['@letter_to' => self::letterTo($s)];
            foreach (self::columns($audience) as [$field]) {
                $value = $contact[$field] ?? $s->get($field);
                $row[] = $field === 'class' && $value === '' ? ($classes[spl_object_id($s)] ?? '') : $value;
            }
            $rows[] = $row;
        }
        return new Table(self::header($audience), $rows, $rows === [] ? [] : range(2, count($rows) + 1));
    }

    /**
     * Own students first, then those of the other classes; a person who is
     * in two classes counts once.
     *
     * @param list<list<Student>> $lists
     * @return list<Student>
     */
    public static function merge(array $lists): array
    {
        $students = [];
        foreach ($lists as $list) {
            foreach ($list as $s) {
                $students[$s->key] ??= $s;
            }
        }
        return array_values($students);
    }

    /**
     * The parents of a student as one family: both names, address, phone
     * and e-mail of the first one, the second fills what is missing.
     * "@family" recognises brothers and sisters: same names, same address.
     *
     * @return array<string, string> see PARENT_COLUMNS
     */
    public static function family(Student $s): array
    {
        $parents = array_values(array_filter([$s->parent(1), $s->parent(2)]));
        $names = array_map(static fn(array $p): string => trim($p['first_name'] . ' ' . $p['last_name']), $parents);
        $first = $parents[0] ?? [];
        $any = static function (string ...$fields) use ($parents): string {
            foreach ($parents as $p) {
                foreach ($fields as $field) {
                    if (($p[$field] ?? '') !== '') {
                        return $p[$field];
                    }
                }
            }
            return '';
        };
        return [
            '@names' => implode(', ', $names),
            '@parent1' => $names[0] ?? '',
            '@parent2' => $names[1] ?? '',
            '@street' => $first['street'] ?? '',
            '@postal_code' => $first['postal_code'] ?? '',
            '@city' => $first['city'] ?? '',
            '@phone' => $any('phone', 'mobile'),
            '@email' => $any('email'),
            '@family' => implode(' – ', array_filter(
                [implode(', ', $names), $first['street'] ?? '', trim(($first['postal_code'] ?? '') . ' ' . ($first['city'] ?? ''))],
                static fn(string $v): bool => $v !== ''
            )),
        ];
    }

    public const TAKES_PART = 'yes';
    public const ADULT = 'adult';
    public const NO_PARENTS = 'no_parents';

    /**
     * Does a student count on the day? With companies everybody; with
     * parents only who has parents in the data and, if only the parents of
     * minors are invited, is no adult on the day (unknown age: takes part).
     *
     * @return self::TAKES_PART|self::ADULT|self::NO_PARENTS
     */
    public static function part(Student $s, string $audience, \DateTimeInterface $day): string
    {
        if (!Audience::isParents($audience)) {
            return self::TAKES_PART;
        }
        if ($audience !== Audience::PARENTS_ALL && $s->isMinorOn($day) === false) {
            return self::ADULT;
        }
        return $s->parent(1) === null && $s->parent(2) === null ? self::NO_PARENTS : self::TAKES_PART;
    }

    /** The day of the conversations, today while there is no date. */
    public static function dayOf(Entry $entry): \DateTimeInterface
    {
        return new \DateTimeImmutable($entry->eventDate ?? 'today');
    }

    /** @return array<int, list<Student>> obj id => active students of the class and of those that agreed */
    private function lists(Entry $entry): array
    {
        $lists = [];
        foreach ([$entry->objId, ...(new DayClasses($this->db))->accepted($entry->id)] as $objId) {
            $lists[$objId] = (new ClassData($this->db, $objId))->students();
        }
        return $lists;
    }

    /**
     * Students without an invitation on a day for parents, and why.
     *
     * @return array{adult: int, no_parents: int}
     */
    public function leftOut(Entry $entry): array
    {
        $count = [self::ADULT => 0, self::NO_PARENTS => 0];
        $audience = Audience::ofEntry($this->db, $entry->id);
        foreach (self::merge(array_values($this->lists($entry))) as $s) {
            $part = self::part($s, $audience, self::dayOf($entry));
            if ($part !== self::TAKES_PART) {
                $count[$part]++;
            }
        }
        return $count;
    }

    /** The students of the day: the object and the classes that agreed (user decision 2026-12-26). */
    private function dayTable(Entry $entry): Table
    {
        $audience = Audience::ofEntry($this->db, $entry->id);
        $lists = $this->lists($entry);
        $students = array_values(array_filter(
            self::merge(array_values($lists)),
            static fn(Student $s): bool => self::part($s, $audience, self::dayOf($entry)) === self::TAKES_PART
        ));
        return self::table($students, count($lists) > 1 ? self::classesOf($lists) : [], $audience);
    }

    /**
     * @param array<int, list<Student>> $lists obj id => students
     * @return array<int, string> spl_object_id => class
     */
    private static function classesOf(array $lists): array
    {
        $classes = [];
        foreach ($lists as $objId => $students) {
            $title = \ilObjSchoolAdministration::lookupClassTitle($objId);
            foreach ($students as $s) {
                $classes[spl_object_id($s)] = $title;
            }
        }
        return $classes;
    }

    /**
     * Rows of a day that belong to one class: for the page of that class,
     * which never sees the students of the others.
     *
     * @return array<string, true> see rowKey()
     */
    public function rowKeys(int $objId): array
    {
        $students = (new ClassData($this->db, $objId))->students();
        $keys = [];
        foreach (self::table($students, self::classesOf([$objId => $students]))->rows as $row) {
            $keys[self::rowKey(array_combine(self::header(), $row))] = true;
        }
        return $keys;
    }

    /**
     * Student number, else name and class.
     *
     * @param array<string, string> $row column => value
     */
    public static function rowKey(array $row): string
    {
        $number = trim((string) ($row['Schülernummer'] ?? ''));
        return $number !== ''
            ? 'n|' . $number
            : 'p|' . mb_strtolower(implode('|', array_map(static fn(string $c): string => trim((string) ($row[$c] ?? '')), ['Nachname', 'Vorname', 'Klasse'])));
    }

    /** "Beispiel GmbH – Herr Meier": one letter per trainer of a company. */
    public static function letterTo(Student $s): string
    {
        return implode(' – ', array_filter([$s->get('c_name'), $s->get('c_contact')], static fn(string $v): bool => $v !== ''));
    }

    public static function mapping(string $audience = Audience::COMPANIES): FieldMapping
    {
        return new FieldMapping(array_values(array_map(static fn(array $c): ?F => $c[1], self::columns($audience))));
    }

    /**
     * Writes the students of the object into the day if they changed.
     * Nothing on a locked day and on a day with a list of the old upload.
     *
     * @return bool the data changed
     */
    public function sync(Entry $entry, string $title): bool
    {
        $entryId = $entry->id;
        if (DayLock::lockedQuietly($entryId) || !$this->isSchoolDay($entryId)) {
            return false;
        }
        $table = $this->dayTable($entry);
        $groups = new PlaceholderMapRepository($this->db);
        // parents: always one invitation per family
        if ($table->header !== self::header() && $groups->get($entryId)['group'] !== self::LETTER_TO) {
            $groups->save($entryId, [], self::LETTER_TO);
        }
        $sources = new SourceRepository($this->db);
        $source = $this->source($entryId);
        if ($source === null) {
            if ($table->rows === []) {
                return false;
            }
            $sources->create($entryId, $title, $table, self::ORIGIN);
            $this->fixMapping($entryId, $table->header);
            // one letter per trainer of a company, changeable in step 2
            if ($groups->get($entryId)['group'] === null) {
                $groups->save($entryId, [], self::LETTER_TO);
            }
            return true;
        }
        $current = $sources->getTable($source, null, true);
        if ($current->header === $table->header && array_map(static fn(array $r): array => array_map('strval', $r), $current->rows) === $table->rows) {
            return false;
        }
        $sources->replaceTable($source, $table);
        $this->fixMapping($entryId, $table->header);
        // new data before the lock: never used accounts are made again with "Aktualisieren" (step 3)
        AutoAccess::markOutdatedQuietly($entry);
        return true;
    }

    /** @param list<string> $header of the rows just written */
    private function fixMapping(int $entryId, array $header): void
    {
        $audience = $header === self::header() ? Audience::COMPANIES : Audience::PARENTS;
        (new EntryMappingRepository($this->db))->save($entryId, $header, self::mapping($audience));
    }
}
