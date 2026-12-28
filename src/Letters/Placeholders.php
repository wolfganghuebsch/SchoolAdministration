<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\School\TrainerName;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\Trainee;

/**
 * Fields of the letters, written as Word merge field «Name» or as
 * placeholder [Name]. They are filled from the columns chosen in the field
 * mapping (placeholder => column). Automatic fields come from the entry and
 * the plugin; each has a Word-safe German name, an English alias and older
 * names that keep working. Names are compared without case, spaces, "-",
 * "_" and with umlauts written out (Word turns "Name Ausbilder" into
 * «Name_Ausbilder»).
 */
final class Placeholders
{
    public const USERNAME = 'Benutzername';
    /** Start password, set only when printing and only for accounts never used. */
    public const START_PASSWORD = 'Startpasswort';
    /** Single-use ILIAS registration code of the letter (Set up booking). */
    public const REG_CODE = 'Registrierungscode';
    /** ILIAS registration page; the code is typed in there. */
    public const REG_LINK = 'Registrierungslink';
    /** Login page; after the login straight to the booking of the object. */
    public const LOGIN_URL = 'LoginAdresse';
    /** Letter date, long ("13. Dezember 2026"). */
    public const DATE = 'Datum';
    public const EVENT_DATE = 'SprechtagDatum';
    public const TIME = 'SprechtagZeit';
    /** Rooms of the teams of this letter. */
    public const ROOMS = 'SprechtagRaeume';
    /** One line per team of this letter: "Team 1 · Raum 102 · Muster, Beispiel". */
    public const TEAMS = 'Teams';
    /** Last names of the teachers of the teams of this letter. */
    public const TEACHERS = 'Lehrkraefte';
    public const REPLY_TO = 'Antwortadresse';
    /** Name of the school (plugin administration). */
    public const SCHOOL = 'Schule';
    public const SALUTATION = 'AnredeBrief';
    public const TRAINEES = 'Azubis';
    public const COUNT = 'AnzahlAzubis';
    /** Old short date (13.12.2026), still filled, not offered any more. */
    public const TODAY = 'Heute';
    /** Old name of LOGIN_URL (there was a public trainer page); the template check asks to replace it. */
    public const TRAINER_PAGE = 'Ausbilder-Seite';

    /** In a value: line break in the letter (Word w:br, Writer text:line-break). */
    public const LINE_BREAK = "\u{2028}";

    public const ACCOUNTS = 'accounts';
    public const CODES = 'codes';

    /**
     * Automatic fields: English alias, older names, mode in which they are
     * filled (null = always), multi-line, invented example, hidden (only an
     * old name, not offered).
     *
     * @var array<string, array{en: string, old?: list<string>, mode?: string, multiline?: bool, example: string, hidden?: bool}>
     */
    public const FIELDS = [
        self::USERNAME => ['en' => 'Username', 'mode' => self::ACCOUNTS, 'example' => 'ausb-mustermann1'],
        self::START_PASSWORD => ['en' => 'StartPassword', 'mode' => self::ACCOUNTS, 'example' => 'Kx7-mP2q-Rt9'],
        self::REG_CODE => ['en' => 'RegistrationCode', 'mode' => self::CODES, 'example' => '8F3K-2QHT'],
        self::REG_LINK => ['en' => 'RegistrationLink', 'mode' => self::CODES, 'example' => 'ilias.example.org'],
        self::LOGIN_URL => ['en' => 'LoginAddress', 'old' => ['Login-Adresse', self::TRAINER_PAGE], 'example' => 'ilias.example.org'],
        self::DATE => ['en' => 'Date', 'example' => '13. Dezember 2026'],
        self::EVENT_DATE => ['en' => 'ConsultationDate', 'old' => ['Sprechtag-Datum'], 'example' => '28.12.2026'],
        self::TIME => ['en' => 'ConsultationTime', 'old' => ['Zeitfenster'], 'example' => '14:00 – 17:30'],
        self::ROOMS => ['en' => 'ConsultationRooms', 'old' => ['Räume'], 'example' => '102, 103'],
        self::TEAMS => ['en' => 'Teams', 'multiline' => true, 'example' => "Team 1 · Raum 102 · Max Muster, Eva Beispiel\u{2028}Team 2 · Raum 103 · Paul Probe"],
        self::TEACHERS => ['en' => 'Teachers', 'old' => ['Lehrkräfte'], 'example' => 'Max Muster, Eva Beispiel, Paul Probe'],
        self::REPLY_TO => ['en' => 'ReplyTo', 'example' => 'sprechtag@schule.example.org'],
        self::SCHOOL => ['en' => 'School', 'example' => 'Berufskolleg Musterstadt'],
        self::SALUTATION => ['en' => 'Salutation', 'old' => ['Anrede-Brief'], 'example' => 'Sehr geehrte Frau Dr. Muster'],
        self::TRAINEES => ['en' => 'Trainees', 'example' => 'Max Beispiel (BFS1), Lena Probe (BFS2)'],
        self::COUNT => ['en' => 'TraineeCount', 'old' => ['Anzahl-Azubis'], 'example' => '2'],
        self::TODAY => ['en' => 'Today', 'hidden' => true, 'example' => '13.12.2026'],
    ];
    /** Always filled by the plugin. */
    public const AUTOMATIC = [
        self::USERNAME, self::START_PASSWORD, self::REG_CODE, self::REG_LINK, self::LOGIN_URL,
        self::EVENT_DATE, self::TIME, self::ROOMS, self::COUNT, self::TODAY,
    ];
    /** Filled by the plugin unless a column is chosen for them explicitly (saved field mapping). */
    public const OPTIONAL_AUTOMATIC = [
        self::SALUTATION, self::TRAINEES, self::DATE, self::TEAMS, self::TEACHERS, self::REPLY_TO, self::SCHOOL,
    ];

    /** @var array<string, string>|null loose name => field */
    private static ?array $names = null;

    /** Name for comparing: lower case, umlauts written out, without spaces, "-", "_" and ".". */
    public static function loose(string $name): string
    {
        $name = strtr(mb_strtolower(trim($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return (string) preg_replace('/[\s_\-.]+/u', '', $name);
    }

    /** The automatic field a name stands for (own name, English alias or older name), else null. */
    public static function canonical(string $name): ?string
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (self::FIELDS as $field => $info) {
                foreach ([$field, $info['en'], ...($info['old'] ?? [])] as $alias) {
                    self::$names[self::loose($alias)] ??= $field;
                }
            }
        }
        return self::$names[self::loose($name)] ?? null;
    }

    /** "13. Dezember 2026"; $months: 1..12 => month name. */
    public static function longDate(int $timestamp, array $months): string
    {
        return (int) date('j', $timestamp) . '. ' . ($months[(int) date('n', $timestamp)] ?? date('m', $timestamp)) . ' ' . date('Y', $timestamp);
    }

    /**
     * Fields offered to Word (field list): the data columns, then the
     * automatic fields of the mode (accounts or codes) that no column has
     * already.
     *
     * @param list<string> $header
     * @return list<string>
     */
    public static function fieldList(array $header, bool $accounts): array
    {
        $fields = array_values(array_filter(array_map('trim', $header), 'strlen'));
        $taken = array_flip(array_map([self::class, 'loose'], $fields));
        foreach (self::offered($accounts) as $field) {
            if (!isset($taken[self::loose($field)])) {
                $fields[] = $field;
            }
        }
        return $fields;
    }

    /**
     * Automatic fields offered in the mode.
     *
     * @return list<string>
     */
    public static function offered(?bool $accounts = null): array
    {
        $mode = $accounts === null ? null : ($accounts ? self::ACCOUNTS : self::CODES);
        return array_values(array_filter(
            array_keys(self::FIELDS),
            static fn(string $f) => !(self::FIELDS[$f]['hidden'] ?? false)
                && ($mode === null || !isset(self::FIELDS[$f]['mode']) || self::FIELDS[$f]['mode'] === $mode)
        ));
    }

    /**
     * Teams of a letter: teams responsible for one of the classes of its
     * trainees, and teams without classes (responsible for all). If no team
     * fits, all teams.
     *
     * @param list<list<string>> $teamClasses classes per team, in the order of the teams
     * @param list<string> $letterClasses classes of the trainees of the letter
     * @return list<int> indexes of the teams
     */
    public static function teamsOfLetter(array $teamClasses, array $letterClasses): array
    {
        $wanted = array_flip(array_map([self::class, 'loose'], $letterClasses));
        $result = [];
        foreach ($teamClasses as $index => $classes) {
            $own = array_map([self::class, 'loose'], $classes);
            if ($own === [] || array_intersect_key(array_flip($own), $wanted) !== []) {
                $result[] = $index;
            }
        }
        return $result === [] ? array_keys($teamClasses) : $result;
    }

    /**
     * "Team 1 · Raum 102 · Max Muster, Eva Beispiel" (empty parts left out).
     *
     * @param list<string> $teachers
     */
    public static function teamLine(string $label, string $roomWord, string $room, array $teachers): string
    {
        $teachers = array_values(array_filter(array_map('trim', $teachers), 'strlen'));
        return implode(' · ', array_filter([
            trim($label),
            trim($room) !== '' ? trim($roomWord . ' ' . trim($room)) : '',
            implode(', ', $teachers),
        ], 'strlen'));
    }

    /**
     * @param array<string, string> $system  values of EVENT_DATE, TIME, ROOMS, TODAY
     * @param array<string, string> $columns placeholder name => column name (field mapping)
     */
    public static function letter(Recipient $recipient, array $system, array $columns, string $neutral = self::NEUTRAL, ?\Closure $trainerChoice = null): Letter
    {
        $trainees = $recipient->getTrainees();
        $company = $recipient->get(F::COMPANY->value);
        // salutation of the trainer chosen by hand (School\TrainerSalutations): fn(company, trainer): male/female/''
        $chosen = static fn(string $contact): string => $trainerChoice !== null ? (string) $trainerChoice($company, $contact) : '';
        $values = [];
        foreach ($columns as $placeholder => $column) {
            $values[(string) $placeholder] = XmlTemplate::key((string) $placeholder) === XmlTemplate::key(self::TRAINEES)
                // [Azubis] with a column: the values of all trainees of the letter
                ? implode(', ', array_values(array_unique(array_filter(
                    array_map(static fn(Trainee $t) => trim($t->get($column)), $trainees),
                    'strlen'
                ))))
                : $recipient->get($column);
            if (\SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping::isContact((string) $placeholder)) {
                // the trainer below the company (DIN 5008): "Herr Probe" in the list -> "Herrn Probe", never "z. Hd."
                $contact = $values[(string) $placeholder];
                $values[(string) $placeholder] = TrainerName::parse($contact, '', $chosen($contact))->addressLine(self::ADDRESS_MALE, self::ADDRESS_FEMALE);
            }
        }
        $names = array_map(
            static fn(Trainee $t) => trim($t->get(F::TRAINEE_FIRST_NAME->value) . ' ' . $t->get(F::TRAINEE_LAST_NAME->value))
                . ($t->get(F::TRAINEE_CLASS->value) !== '' ? ' (' . $t->get(F::TRAINEE_CLASS->value) . ')' : ''),
            $trainees
        );
        $automatic = [
            self::SALUTATION => self::trainerSalutation($recipient, $neutral, $chosen),
            self::COUNT => (string) count($trainees),
            self::TRAINEES => implode(', ', array_filter(array_map('trim', $names), 'strlen')),
        ];
        $items = array_map(static function (Trainee $t) use ($columns): array {
            $item = [];
            foreach ($columns as $placeholder => $column) {
                $item[(string) $placeholder] = $t->get($column);
            }
            return $item;
        }, $trainees);

        return new Letter($values + $system + $automatic, $items, $recipient->getDisplayName());
    }

    /**
     * «AnredeBrief»: a salutation column wins as before; else the trainer
     * field is read ("Herr Meyer", "Meyer, Max" with a choice by hand), and
     * without a known salutation the neutral one (nothing is guessed).
     *
     * @param \Closure(string): string $chosen
     */
    private static function trainerSalutation(Recipient $recipient, string $neutral, \Closure $chosen): string
    {
        $salutation = $recipient->get(F::TRAINER_SALUTATION->value);
        $title = $recipient->get(F::TRAINER_TITLE->value);
        $last = $recipient->get(F::TRAINER_LAST_NAME->value);
        if (Student::genderOf($salutation) !== Student::UNKNOWN) {
            return self::salutation($salutation, $title, $last, $neutral);
        }
        $trainer = TrainerName::parse($last, '', $chosen($last));
        if (!$trainer->clear || $trainer->gender === Student::UNKNOWN || $trainer->last === '') {
            return $neutral;
        }
        return self::salutation(
            $trainer->gender === Student::MALE ? 'Herr' : 'Frau',
            $trainer->title !== '' ? $trainer->title : $title,
            $trainer->last,
            $neutral
        );
    }

    /** Address words in front of the trainer's name (DIN 5008). */
    public const ADDRESS_MALE = 'Herrn';
    public const ADDRESS_FEMALE = 'Frau';

    /** Neutral salutation if nothing else is set. */
    public const NEUTRAL = 'Sehr geehrte Damen und Herren';

    /**
     * "Sehr geehrte Frau Dr. Muster" / "Sehr geehrter Herr Muster" with a
     * trainer salutation in the data, else the neutral salutation.
     */
    public static function salutation(string $salutation, string $title, string $lastName, string $neutral = self::NEUTRAL): string
    {
        $s = mb_strtolower(trim($salutation));
        $name = trim(trim($title) . ' ' . trim($lastName));
        if ($name !== '' && in_array($s, ['frau', 'fr.', 'ms', 'ms.', 'mrs', 'mrs.'], true)) {
            return 'Sehr geehrte Frau ' . $name;
        }
        if ($name !== '' && in_array($s, ['herr', 'hr.', 'mr', 'mr.'], true)) {
            return 'Sehr geehrter Herr ' . $name;
        }
        return $neutral;
    }
}
