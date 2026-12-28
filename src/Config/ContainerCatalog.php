<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Categories and groups in the repository that can serve as areas.
 */
final class ContainerCatalog
{
    public const TYPES = ['cat', 'grp'];

    /** @var array<int, array{title: string, type: string, parent: string}>|null */
    private ?array $containers = null;

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, array{title: string, type: string, parent: string}> ref id => data */
    public function getContainers(): array
    {
        if ($this->containers !== null) {
            return $this->containers;
        }
        $this->containers = [];
        $set = $this->db->query(
            'SELECT r.ref_id, o.title, o.type, po.title parent_title, t.parent parent_ref '
            . 'FROM object_reference r '
            . 'JOIN object_data o ON o.obj_id = r.obj_id '
            . 'JOIN tree t ON t.child = r.ref_id AND t.tree = 1 '
            . 'LEFT JOIN object_reference pr ON pr.ref_id = t.parent '
            . 'LEFT JOIN object_data po ON po.obj_id = pr.obj_id '
            . 'WHERE r.deleted IS NULL AND ' . $this->db->in('o.type', self::TYPES, false, 'text') . ' '
            . 'ORDER BY o.title'
        );
        while ($row = $this->db->fetchAssoc($set)) {
            $this->containers[(int) $row['ref_id']] = [
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                // the root is called "Magazin" like in the core repository tree
                'parent' => (int) ($row['parent_ref'] ?? 0) === (int) ROOT_FOLDER_ID
                    ? self::rootTitle()
                    : (string) ($row['parent_title'] ?? ''),
            ];
        }
        return $this->containers;
    }

    private static function rootTitle(): string
    {
        global $DIC;
        return $DIC->language()->txt('repository');
    }

    public function exists(int $refId): bool
    {
        return isset($this->getContainers()[$refId]);
    }

    public function isCategory(int $refId): bool
    {
        return ($this->getContainers()[$refId]['type'] ?? '') === 'cat';
    }

    public function getTitle(int $refId): string
    {
        $c = $this->getContainers()[$refId] ?? null;
        if ($c === null) {
            return '#' . $refId;
        }
        return $c['parent'] !== '' ? $c['parent'] . ' › ' . $c['title'] : $c['title'];
    }

    /** @return list<string> */
    public function getLabels(): array
    {
        return array_map(fn(int $id) => LabeledId::encode($this->getTitle($id), $id), array_keys($this->getContainers()));
    }

    /**
     * @param list<int> $refIds
     * @return list<string>
     */
    public function toLabels(array $refIds): array
    {
        return array_map(fn(int $id) => LabeledId::encode($this->getTitle($id), $id), $refIds);
    }

    /**
     * @param list<int> $refIds
     * @return list<int>
     */
    public function filterValid(array $refIds): array
    {
        return array_values(array_filter($refIds, fn(int $id) => $this->exists($id)));
    }

    public function getLink(int $refId): string
    {
        return \ilLink::_getStaticLink($refId);
    }
}
