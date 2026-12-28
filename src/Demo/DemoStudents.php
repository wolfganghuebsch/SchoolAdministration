<?php

declare(strict_types=1);

namespace SchoolAdministration\Demo;

/**
 * The invented student list of the demo data: 20 students (13 minors with
 * parents, 7 adults), several of them with the same company. All names,
 * addresses, numbers and mails are made up; mails use the reserved top
 * level domain ".example" (RFC 2606). A few values are left out on
 * purpose, so "Lücken finden" has something to show. Column names are the
 * usual ones of the school administration program (ImportProfile).
 */
final class DemoStudents
{
    public const HEADER = ['Nr', 'Name', 'Vorname', 'Anrede', 'Geburtsdatum', 'Klasse', 'Mail', 'Strasse', 'PLZ', 'Ort', 'Tel', 'Mobil',
        'ErzBer1Name', 'ErzBer1Vorname', 'ErzBer1Strasse', 'ErzBer1PLZ', 'ErzBer1Ort', 'ErzBer1Tel', 'ErzBer1Mail',
        'ErzBer2Name', 'ErzBer2Vorname', 'ErzBer2Mail',
        'Betr1Name', 'Betr1Strasse', 'Betr1PLZ', 'Betr1Ort', 'Betr1Anspr', 'Betr1Tel1', 'Betr1Mail'];

    /** name, street, postal code, city, contact, phone, mail */
    private const COMPANIES = [
        ['Muster Metallbau GmbH', 'Industriestraße 12', '12345', 'Musterstadt', 'Herr Max Mustermann', '01234 567810', 'max.mustermann@muster-metallbau.example'],
        ['Beispiel Elektro KG', 'Am Werk 3', '12346', 'Musterstadt', 'Frau Erika Beispiel', '01234 567820', 'erika.beispiel@beispiel-elektro.example'],
        ['Probe Autohaus GmbH', 'Ringstraße 45', '23456', 'Beispielhausen', 'Herr Paul Probe', '02345 678930', 'paul.probe@probe-autohaus.example'],
        ['Testfeld Holztechnik', 'Waldweg 7', '23457', 'Beispielhausen', 'Frau Lena Testfeld', '', 'lena.testfeld@testfeld-holz.example'],
        ['Demo Anlagenbau AG', 'Hafenstraße 101', '34567', 'Testdorf', 'Frau Jana Demo', '03456 789050', 'jana.demo@demo-anlagenbau.example'],
        ['Platzhalter Logistik GmbH', 'Lagerallee 9', '45678', 'Probeheim', 'Herr Tom Platzhalter', '04567 890170', 'tom.platzhalter@platzhalter-logistik.example'],
    ];

    /** last name, first name, salutation, age in years, company index */
    private const STUDENTS = [
        ['Becker', 'Lukas', 'Herr', 16, 0], ['Schulz', 'Mia', 'Frau', 17, 0], ['Wagner', 'Finn', 'Herr', 16, 1],
        ['Hoffmann', 'Emma', 'Frau', 17, 2], ['Koch', 'Jonas', 'Herr', 19, 2], ['Richter', 'Lea', 'Frau', 16, 2],
        ['Klein', 'Noah', 'Herr', 17, 3], ['Wolf', 'Sophie', 'Frau', 20, 4], ['Neumann', 'Elias', 'Herr', 16, 5],
        ['Schwarz', 'Hannah', 'Frau', 18, 5], ['Zimmermann', 'Leon', 'Herr', 17, 5], ['Braun', 'Lina', 'Frau', 21, 0],
        ['Krüger', 'Paul', 'Herr', 16, 1], ['Hartmann', 'Marie', 'Frau', 19, 3], ['Lange', 'Felix', 'Herr', 17, 4],
        ['Werner', 'Clara', 'Frau', 18, 1], ['Krause', 'Luis', 'Herr', 16, 4], ['Meier', 'Ida', 'Frau', 22, 2],
        ['Schmitt', 'Ben', 'Herr', 17, 3], ['Fischer', 'Nele', 'Frau', 16, 5],
    ];

    private const STREETS = ['Lindenweg', 'Birkenstraße', 'Ahornallee', 'Eichenring', 'Ulmenpfad', 'Kastanienweg'];
    private const CITIES = [['12345', 'Musterstadt'], ['23456', 'Beispielhausen'], ['34567', 'Testdorf'], ['45678', 'Probeheim']];

    /**
     * @return list<array<string, string>> one row per student (header => value)
     */
    public static function rows(string $class, \DateTimeImmutable $today): array
    {
        $rows = [];
        foreach (self::STUDENTS as $i => [$last, $first, $salutation, $age, $c]) {
            $company = self::COMPANIES[$c];
            [$postal, $city] = self::CITIES[$i % count(self::CITIES)];
            $street = self::STREETS[$i % count(self::STREETS)] . ' ' . (1 + ($i * 7) % 40);
            // birthdays spread over the year, the age is reached already
            $birth = $today->modify('-' . $age . ' years')->modify('-' . (20 + $i * 13) . ' days');
            $login = self::ascii($first . '.' . $last);
            $minor = $age < 18;
            $row = [
                'Nr' => (string) (9001 + $i),
                'Name' => $last,
                'Vorname' => $first,
                'Anrede' => $salutation,
                'Geburtsdatum' => $birth->format('d.m.Y'),
                'Klasse' => $class,
                // gaps on purpose: one student without mail, one without phone
                'Mail' => $i === 6 ? '' : $login . '@schule.example',
                'Strasse' => $street,
                'PLZ' => $postal,
                'Ort' => $city,
                'Tel' => $i === 3 ? '' : '01234 5600' . sprintf('%02d', $i + 1),
                'Mobil' => '0170 99900' . sprintf('%02d', $i + 1),
            ];
            // parents: minors only; one minor without parents on purpose ("Eltern fehlen")
            $parentFirst = $salutation === 'Herr' ? 'Sabine' : 'Thomas';
            $hasParent = $minor && $i !== 16;
            $row += [
                'ErzBer1Name' => $hasParent ? $last : '',
                'ErzBer1Vorname' => $hasParent ? $parentFirst : '',
                'ErzBer1Strasse' => $hasParent ? $street : '',
                'ErzBer1PLZ' => $hasParent ? $postal : '',
                'ErzBer1Ort' => $hasParent ? $city : '',
                'ErzBer1Tel' => $hasParent ? '01234 5700' . sprintf('%02d', $i + 1) : '',
                'ErzBer1Mail' => $hasParent ? self::ascii($parentFirst . '.' . $last) . '@eltern.example' : '',
                'ErzBer2Name' => $hasParent && $i % 3 === 0 ? $last : '',
                'ErzBer2Vorname' => $hasParent && $i % 3 === 0 ? 'Andrea' : '',
                'ErzBer2Mail' => $hasParent && $i % 3 === 0 ? self::ascii('andrea.' . $last) . '@eltern.example' : '',
            ];
            $row += array_combine(
                ['Betr1Name', 'Betr1Strasse', 'Betr1PLZ', 'Betr1Ort', 'Betr1Anspr', 'Betr1Tel1', 'Betr1Mail'],
                $company
            );
            $rows[] = $row;
        }
        return $rows;
    }

    private static function ascii(string $name): string
    {
        return mb_strtolower(strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue']));
    }
}
