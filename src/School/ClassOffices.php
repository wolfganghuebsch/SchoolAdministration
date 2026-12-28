<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Klassenämter of an object (user decision 2026-12-18, tab "Übersicht"):
 * class speaker and deputy (students of the class), parent representative
 * and deputy (a parent of the class list or typed by hand, with phone and
 * e-mail). One person per office (xsa_office). Deleted with the object.
 */
final class ClassOffices
{
    public const SPEAKER = 'speaker';
    public const SPEAKER_DEPUTY = 'speaker_dep';
    public const PARENTS = 'parents';
    public const PARENTS_DEPUTY = 'parents_dep';

    public const STUDENT_OFFICES = [self::SPEAKER, self::SPEAKER_DEPUTY];
    public const PARENT_OFFICES = [self::PARENTS, self::PARENTS_DEPUTY];

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** @return array<string, array{student_id: int, parent_n: int, name: string, phone: string, email: string}> office => holder */
    public function all(): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_office WHERE obj_id = %s', ['integer'], [$this->objId]);
        $result = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $result[(string) $row['office']] = [
                'student_id' => (int) $row['student_id'],
                'parent_n' => (int) $row['parent_n'],
                'name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
            ];
        }
        return $result;
    }

    /** Sets or (empty) clears an office. */
    public function set(string $office, int $studentId, int $parentN, string $name, string $phone, string $email): void
    {
        if (!in_array($office, [...self::STUDENT_OFFICES, ...self::PARENT_OFFICES], true)) {
            return;
        }
        if ($studentId <= 0 && trim($name) === '') {
            $this->db->manipulateF('DELETE FROM xsa_office WHERE obj_id = %s AND office = %s', ['integer', 'text'], [$this->objId, $office]);
            return;
        }
        $this->db->replace('xsa_office', ['obj_id' => ['integer', $this->objId], 'office' => ['text', $office]], [
            'student_id' => ['integer', max(0, $studentId)],
            'parent_n' => ['integer', $parentN],
            'name' => ['text', mb_substr(trim($name), 0, 255)],
            'phone' => ['text', mb_substr(trim($phone), 0, 100)],
            'email' => ['text', mb_substr(trim($email), 0, 255)],
        ]);
    }

    public function deleteAll(): void
    {
        $this->db->manipulateF('DELETE FROM xsa_office WHERE obj_id = %s', ['integer'], [$this->objId]);
    }
}
