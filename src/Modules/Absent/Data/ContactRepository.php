<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/** Contact persons of the Absentismus module (social work, counselling …). */
final class ContactRepository
{
    private const CONTACTS = 'xsa_abs_contact';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * @return list<array{id: int, full_name: string, role: string, usr_id: int, email: string, phone: string, forms: list<int>, active: bool}>
     */
    public function contacts(): array
    {
        $set = $this->db->query('SELECT * FROM ' . self::CONTACTS . ' ORDER BY full_name, id');
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[] = $this->toContact($row);
        }
        return $all;
    }

    /** @return array{id: int, full_name: string, role: string, usr_id: int, email: string, phone: string, forms: list<int>, active: bool}|null */
    public function contact(int $id): ?array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::CONTACTS . ' WHERE id = %s', ['integer'], [$id]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toContact($row) : null;
    }

    /** @param list<int> $forms empty = all school forms */
    public function saveContact(int $id, string $name, string $role, int $usrId, string $email, string $phone, array $forms, bool $active = true): int
    {
        $values = [
            'full_name' => ['text', mb_substr(trim($name), 0, 255)],
            'role' => ['text', mb_substr(trim($role), 0, 255)],
            'usr_id' => ['integer', $usrId],
            'email' => ['text', mb_substr(trim($email), 0, 255)],
            'phone' => ['text', mb_substr(trim($phone), 0, 64)],
            'forms' => ['text', (string) json_encode(array_values(array_map('intval', $forms)))],
            'active' => ['integer', $active ? 1 : 0],
        ];
        if ($id > 0) {
            $this->db->update(self::CONTACTS, $values, ['id' => ['integer', $id]]);
            return $id;
        }
        $id = $this->db->nextId(self::CONTACTS);
        $this->db->insert(self::CONTACTS, $values + ['id' => ['integer', $id]]);
        return $id;
    }

    public function deleteContact(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::CONTACTS . ' WHERE id = %s', ['integer'], [$id]);
    }

    /** @param array<string, mixed> $row */
    private function toContact(array $row): array
    {
        $forms = json_decode((string) ($row['forms'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'full_name' => (string) $row['full_name'],
            'role' => (string) ($row['role'] ?? ''),
            'usr_id' => (int) $row['usr_id'],
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'forms' => is_array($forms) ? array_values(array_map('intval', $forms)) : [],
            'active' => (int) ($row['active'] ?? 1) === 1,
        ];
    }
}
