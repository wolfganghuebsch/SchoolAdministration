<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * The parents and companies of the students (tabs "Eltern" and
 * "Betriebe", user decision 2026-12-17): they are no own data, only
 * views of the students' records. A company with several trainees is
 * listed (and mailed) once.
 */
final class Contacts
{
    /**
     * One row per parent of a student (parent 2 left out if it is parent 1 again).
     *
     * @param list<Student> $students
     * @return list<array{id: string, student: int, n: int, name: string, child: string, phone: string, email: string}>
     */
    public static function parents(array $students): array
    {
        $rows = [];
        foreach ($students as $s) {
            $first = null;
            foreach ([1, 2] as $n) {
                $p = $s->parent($n);
                if ($p === null) {
                    continue;
                }
                $name = trim($p['last_name'] . ', ' . $p['first_name'], ', ');
                $same = mb_strtolower($name . '|' . $p['email']);
                if ($first === $same) {
                    continue;
                }
                $first ??= $same;
                $rows[] = [
                    'id' => $s->id . '-' . $n,
                    'student' => $s->id,
                    'n' => $n,
                    'name' => $name,
                    'child' => trim($s->lastName() . ', ' . $s->firstName(), ', '),
                    'phone' => $p['phone'] !== '' ? $p['phone'] : $p['mobile'],
                    'email' => $p['email'],
                ];
            }
        }
        return $rows;
    }

    /**
     * One row per company and trainer (same name and contact person,
     * case ignored); the first non-empty phone, e-mail and address win.
     *
     * @param list<Student> $students
     * @return list<array{id: string, name: string, contact: string, phone: string, email: string, city: string, students: list<int>, trainees: list<string>}>
     */
    public static function companies(array $students): array
    {
        $rows = [];
        foreach ($students as $s) {
            $name = $s->get('c_name');
            $contact = $s->get('c_contact');
            if ($name === '' && $contact === '') {
                continue;
            }
            $key = substr(md5(self::norm($name) . '|' . self::norm($contact)), 0, 12);
            $row = $rows[$key] ?? ['id' => $key, 'name' => $name, 'contact' => $contact, 'phone' => '', 'email' => '', 'city' => '', 'students' => [], 'trainees' => []];
            foreach (['phone' => 'c_phone', 'email' => 'c_email', 'city' => 'c_city'] as $k => $field) {
                if ($row[$k] === '') {
                    $row[$k] = $s->get($field);
                }
            }
            $row['students'][] = $s->id;
            $row['trainees'][] = trim($s->firstName() . ' ' . $s->lastName());
            $rows[$key] = $row;
        }
        return array_values($rows);
    }

    /**
     * Valid e-mail addresses, each once (several in one field separated by , or ;).
     *
     * @param list<string> $values
     * @return list<string>
     */
    public static function emails(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            foreach (preg_split('/[,;\s]+/', $value) ?: [] as $mail) {
                $mail = trim($mail);
                if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false) {
                    $result[mb_strtolower($mail)] ??= $mail;
                }
            }
        }
        return array_values($result);
    }

    private static function norm(string $value): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($value)));
    }
}
