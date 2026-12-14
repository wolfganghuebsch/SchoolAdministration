<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub\ClassGroups;

/**
 * Native ILIAS groups chosen as class groups of an entry. Only the
 * reference and the class name are stored; members are always read live
 * from the group.
 */
final class ClassGroupRepository
{
    private const TABLE = 'xsa_class_group';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, string> group ref id => class name */
    public function getByEntry(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT ref_id, class_name FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY class_name',
            ['integer'],
            [$entryId]
        );
        $groups = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $groups[(int) $row['ref_id']] = (string) ($row['class_name'] ?? '');
        }
        return $groups;
    }

    /**
     * Stores the chosen groups. Groups already chosen keep their class
     * name, new ones get the suggested name.
     *
     * @param list<int>             $refIds
     * @param callable(int): string $suggest ref id => suggested class name
     */
    public function saveSelection(int $entryId, array $refIds, callable $suggest): void
    {
        $current = $this->getByEntry($entryId);
        $this->deleteByEntry($entryId);
        foreach (array_unique($refIds) as $refId) {
            $this->insert($entryId, $refId, $current[$refId] ?? $suggest($refId));
        }
    }

    public function setClassName(int $entryId, int $refId, string $name): void
    {
        $this->db->update(
            self::TABLE,
            ['class_name' => ['text', mb_substr(trim($name), 0, 255)]],
            ['entry_id' => ['integer', $entryId], 'ref_id' => ['integer', $refId]]
        );
    }

    public function deleteByEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    public function copy(int $fromEntryId, int $toEntryId): void
    {
        foreach ($this->getByEntry($fromEntryId) as $refId => $name) {
            $this->insert($toEntryId, $refId, $name);
        }
    }

    private function insert(int $entryId, int $refId, string $name): void
    {
        $this->db->insert(self::TABLE, [
            'entry_id' => ['integer', $entryId],
            'ref_id' => ['integer', $refId],
            'class_name' => ['text', mb_substr($name, 0, 255)],
        ]);
    }
}
