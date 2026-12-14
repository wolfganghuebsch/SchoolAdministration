<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Areas of an entity: its home area (one category, where the modules put
 * their groups), the start page after login and further containers the
 * entity's roles should have access to. The kind of start page is a
 * plugin setting; a chosen category or group is the row with is_start = 1.
 */
final class EntityAreaRepository
{
    private const TABLE = 'xsa_entity_area';
    private const HOME_TABLE = 'xsa_entity_home';

    /** Start page: the ILIAS dashboard (default). */
    public const START_DASHBOARD = 'dashboard';
    /** Start page: the home area. */
    public const START_HOME = 'home';
    /** Start page: a page of the plugin (not available yet). */
    public const START_PLUGIN = 'plugin';
    /** Start page: another category or group. */
    public const START_OTHER = 'other';
    public const START_MODES = [self::START_DASHBOARD, self::START_HOME, self::START_PLUGIN, self::START_OTHER];

    private ?Settings $settings;

    public function __construct(private readonly \ilDBInterface $db, ?Settings $settings = null)
    {
        $this->settings = $settings;
    }

    public function getStartMode(Entity $entity): string
    {
        $mode = $this->settings()->get('area_start_' . $entity->value);
        if (in_array($mode, self::START_MODES, true)) {
            return $mode;
        }
        return $this->getStartPage($entity) !== null ? self::START_OTHER : self::START_DASHBOARD;
    }

    public function saveStartMode(Entity $entity, string $mode): void
    {
        $this->settings()->set('area_start_' . $entity->value, in_array($mode, self::START_MODES, true) ? $mode : self::START_DASHBOARD);
    }

    /** Container the entity starts in after login, or null (dashboard, nothing chosen). */
    public function getStartTarget(Entity $entity): ?int
    {
        return match ($this->getStartMode($entity)) {
            self::START_HOME => $this->getHomeArea($entity),
            self::START_OTHER => $this->getStartPage($entity),
            default => null,
        };
    }

    public function getStartPage(Entity $entity): ?int
    {
        $set = $this->db->queryF(
            'SELECT ref_id FROM ' . self::TABLE . ' WHERE entity = %s AND is_start = 1',
            ['text'],
            [$entity->value]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? (int) $row['ref_id'] : null;
    }

    /** @return list<int> additional containers, without the start page */
    public function getContainers(Entity $entity): array
    {
        $set = $this->db->queryF(
            'SELECT ref_id FROM ' . self::TABLE . ' WHERE entity = %s AND is_start = 0 ORDER BY ref_id',
            ['text'],
            [$entity->value]
        );
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['ref_id'];
        }
        return $ids;
    }

    /** @return list<int> start page first, then the home area and the additional containers */
    public function getAllContainers(Entity $entity): array
    {
        $start = $this->getStartTarget($entity);
        $home = $this->getHomeArea($entity);
        return array_values(array_unique(array_merge(
            $start ? [$start] : [],
            $home ? [$home] : [],
            $this->getContainers($entity)
        )));
    }

    public function getHomeArea(Entity $entity): ?int
    {
        $set = $this->db->queryF(
            'SELECT ref_id FROM ' . self::HOME_TABLE . ' WHERE entity = %s',
            ['text'],
            [$entity->value]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? (int) $row['ref_id'] : null;
    }

    public function saveHomeArea(Entity $entity, ?int $refId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::HOME_TABLE . ' WHERE entity = %s', ['text'], [$entity->value]);
        if ($refId !== null && $refId > 0) {
            $this->db->insert(self::HOME_TABLE, [
                'entity' => ['text', $entity->value],
                'ref_id' => ['integer', $refId],
            ]);
        }
    }

    /** @param list<int> $containers */
    public function save(Entity $entity, ?int $startPage, array $containers): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entity = %s', ['text'], [$entity->value]);
        if ($startPage !== null) {
            $this->insert($entity, $startPage, true);
        }
        foreach (array_unique($containers) as $refId) {
            if ($refId !== $startPage) {
                $this->insert($entity, $refId, false);
            }
        }
    }

    private function insert(Entity $entity, int $refId, bool $isStart): void
    {
        $this->db->insert(self::TABLE, [
            'entity' => ['text', $entity->value],
            'ref_id' => ['integer', $refId],
            'is_start' => ['integer', (int) $isStart],
        ]);
    }

    private function settings(): Settings
    {
        return $this->settings ??= new Settings();
    }
}
