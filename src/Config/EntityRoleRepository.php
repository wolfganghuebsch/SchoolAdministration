<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Mapping entity => ILIAS global roles. A role may belong to several entities.
 */
final class EntityRoleRepository
{
    private const TABLE = 'xsa_entity_role';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<int> */
    public function getRoles(Entity $entity): array
    {
        $set = $this->db->queryF(
            'SELECT role_id FROM ' . self::TABLE . ' WHERE entity = %s ORDER BY role_id',
            ['text'],
            [$entity->value]
        );
        $roles = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $roles[] = (int) $row['role_id'];
        }
        return $roles;
    }

    /** @return array<string, list<int>> entity value => role ids */
    public function getAll(): array
    {
        $all = [];
        foreach (Entity::cases() as $entity) {
            $all[$entity->value] = $this->getRoles($entity);
        }
        return $all;
    }

    /** @param list<int> $roleIds */
    public function setRoles(Entity $entity, array $roleIds): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entity = %s', ['text'], [$entity->value]);
        foreach (array_unique($roleIds) as $roleId) {
            $this->db->insert(self::TABLE, [
                'entity' => ['text', $entity->value],
                'role_id' => ['integer', $roleId],
            ]);
        }
    }

    public function deleteAll(): void
    {
        $this->db->manipulate('DELETE FROM ' . self::TABLE);
    }
}
