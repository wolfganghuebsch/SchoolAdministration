<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Reads and (only on explicit request) sets access of roles to areas:
 * "visible" and "read" on the containers and the ILIAS start page per role.
 */
final class AreaAccessService
{
    /** Start page types of core (ilUserStartingPointRepository). */
    public const START_DASHBOARD = 1;
    public const START_REPOSITORY_OBJ = 16;
    public const ACCESS_OPERATIONS = ['visible', 'read'];

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilRbacReview $review,
        private readonly \ilRbacAdmin $admin
    ) {
    }

    /** @return array{visible: bool, read: bool} */
    public function getAccess(int $roleId, int $refId): array
    {
        $ops = array_map('intval', $this->review->getActiveOperationsOfRole($refId, $roleId));
        return [
            'visible' => in_array(\ilRbacReview::_getOperationIdByName('visible'), $ops, true),
            'read' => in_array(\ilRbacReview::_getOperationIdByName('read'), $ops, true),
        ];
    }

    public function hasAccess(int $roleId, int $refId): bool
    {
        $access = $this->getAccess($roleId, $refId);
        return $access['visible'] && $access['read'];
    }

    /**
     * Adds operations to the permissions a role has on an object; existing
     * permissions are kept.
     *
     * @param list<string> $operations
     */
    public function grant(int $roleId, int $refId, array $operations): void
    {
        $current = array_map('intval', $this->review->getActiveOperationsOfRole($refId, $roleId));
        $add = array_map('intval', \ilRbacReview::_getOperationIdsByName($operations));
        $this->admin->grantPermission($roleId, array_values(array_unique(array_merge($current, $add))), $refId);
    }

    /**
     * Role based start page rules like core reads them
     * (ilUserStartingPointRepository::getRolesWithStartingPoint): ordered
     * by position, a later row of the same role replaces the earlier one
     * but keeps its place.
     *
     * @return array<int, array{id: int, type: int, ref_id: int, ids: list<int>}> role id => rule
     */
    public function getRoleRules(): array
    {
        $set = $this->db->queryF(
            'SELECT id, starting_point, starting_object, rule_options FROM usr_starting_point WHERE rule_options LIKE %s ORDER BY position ASC',
            ['text'],
            ['%role_id%']
        );
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $options = @unserialize((string) $row['rule_options'], ['allowed_classes' => false]);
            if (is_array($options) && isset($options['role_id'])) {
                $rows[] = ['role' => (int) $options['role_id'], 'id' => (int) $row['id'], 'type' => (int) $row['starting_point'], 'ref_id' => (int) $row['starting_object']];
            }
        }
        return self::rulesByRole($rows);
    }

    /**
     * @param list<array{role: int, id: int, type: int, ref_id: int}> $rows ordered by position
     * @return array<int, array{id: int, type: int, ref_id: int, ids: list<int>}>
     */
    public static function rulesByRole(array $rows): array
    {
        $rules = [];
        foreach ($rows as $row) {
            $ids = $rules[$row['role']]['ids'] ?? [];
            $ids[] = $row['id'];
            $rules[$row['role']] = ['id' => $row['id'], 'type' => $row['type'], 'ref_id' => $row['ref_id'], 'ids' => $ids];
        }
        return $rules;
    }

    /**
     * Role whose rule core uses for a user with these roles: the first role
     * (by position) that the user has; null = no rule, the ILIAS default.
     *
     * @param array<int, array{id: int, type: int, ref_id: int, ids: list<int>}> $rules
     * @param list<int> $assignedRoles
     */
    public static function winningRole(array $rules, array $assignedRoles): ?int
    {
        foreach (array_keys($rules) as $roleId) {
            if (in_array($roleId, $assignedRoles, true)) {
                return $roleId;
            }
        }
        return null;
    }

    /**
     * Current role based start page rule of a role (the one core uses).
     *
     * @return array{id: int, type: int, ref_id: int, ids: list<int>}|null
     */
    public function getStartingPoint(int $roleId): ?array
    {
        return $this->getRoleRules()[$roleId] ?? null;
    }

    /**
     * Role rules that point to one of these ref ids (a deleted object) are
     * set back to the dashboard; returns how many.
     *
     * @param list<int> $refIds
     */
    public function resetStartingPointsTo(array $refIds): int
    {
        $count = 0;
        foreach ($this->getRoleRules() as $roleId => $rule) {
            if ($rule['type'] === self::START_REPOSITORY_OBJ && in_array($rule['ref_id'], $refIds, true)) {
                $this->setStartingPoint($roleId, null);
                $count++;
            }
        }
        return $count;
    }

    /**
     * True if the role starts at the container ($refId) or, with $refId
     * null, at the dashboard (no role rule = the ILIAS default, the dashboard).
     */
    public function isStartingPointSet(int $roleId, ?int $refId): bool
    {
        $sp = $this->getStartingPoint($roleId);
        if ($refId === null) {
            return $sp === null || $sp['type'] === self::START_DASHBOARD;
        }
        return $sp !== null && $sp['type'] === self::START_REPOSITORY_OBJ && $sp['ref_id'] === $refId;
    }

    /**
     * Sets the role based start page of a role, like Administration > Users >
     * Settings > Start page: a repository object, or with $refId null the dashboard.
     */
    public function setStartingPoint(int $roleId, ?int $refId): void
    {
        $type = $refId === null ? self::START_DASHBOARD : self::START_REPOSITORY_OBJ;
        $refId ??= 0;
        $existing = $this->getStartingPoint($roleId);
        if ($existing !== null) {
            // also older duplicate rows of the role: core would use the last one
            foreach ($existing['ids'] as $id) {
                $this->db->update(
                    'usr_starting_point',
                    [
                        'starting_point' => ['integer', $type],
                        'starting_object' => ['integer', $refId],
                    ],
                    ['id' => ['integer', $id]]
                );
            }
            return;
        }
        $set = $this->db->query('SELECT MAX(position) max_pos FROM usr_starting_point');
        $row = $this->db->fetchAssoc($set);
        $this->db->insert('usr_starting_point', [
            'id' => ['integer', $this->db->nextId('usr_starting_point')],
            'starting_point' => ['integer', $type],
            'starting_object' => ['integer', $refId],
            'position' => ['integer', (int) ($row['max_pos'] ?? 0) + 10],
            'rule_type' => ['integer', 2],
            'rule_options' => ['text', serialize(['role_id' => (string) $roleId])],
            'calendar_view' => ['integer', 0],
            'calendar_period' => ['integer', 0],
        ]);
    }
}
