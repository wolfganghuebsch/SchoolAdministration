<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

/**
 * Stores the module entries of the hubs (table xsa_entry).
 */
final class EntryRepository
{
    private const TABLE = 'xsa_entry';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<Entry> entries of a hub, in their order */
    public function getByObject(int $objId): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE obj_id = %s ORDER BY sort, title',
            ['integer'],
            [$objId]
        );
        $entries = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $entries[] = $this->toEntry($row);
        }
        return $entries;
    }

    /** The entry if it belongs to the hub, else null. */
    public function get(int $id, int $objId): ?Entry
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE id = %s AND obj_id = %s',
            ['integer', 'integer'],
            [$id, $objId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toEntry($row) : null;
    }

    /** Object of an entry, 0 if the entry does not exist. */
    public function objIdOf(int $id): int
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT obj_id FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]));
        return $row ? (int) $row['obj_id'] : 0;
    }

    public function create(int $objId, string $module, string $title, string $description = '', ?string $eventDate = null): Entry
    {
        $id = $this->db->nextId(self::TABLE);
        $set = $this->db->queryF('SELECT MAX(sort) s FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$objId]);
        $row = $this->db->fetchAssoc($set);
        $entry = new Entry($id, $objId, $module, $title, $description, (int) ($row['s'] ?? 0) + 10, time(), $eventDate);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', $entry->id],
            'obj_id' => ['integer', $entry->objId],
            'module' => ['text', $entry->module],
            'title' => ['text', $entry->title],
            'description' => ['text', $entry->description],
            'sort' => ['integer', $entry->sort],
            'created' => ['integer', $entry->created],
            'event_date' => ['date', $entry->eventDate],
            'is_online' => ['integer', (int) $entry->online],
        ]);
        return $entry;
    }

    public function update(Entry $entry): void
    {
        $this->db->update(self::TABLE, [
            'title' => ['text', $entry->title],
            'description' => ['text', $entry->description],
            'sort' => ['integer', $entry->sort],
            'event_date' => ['date', $entry->eventDate],
            'is_online' => ['integer', (int) $entry->online],
        ], ['id' => ['integer', $entry->id]]);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
    }

    /** @param array<string, mixed> $row */
    private function toEntry(array $row): Entry
    {
        return new Entry(
            (int) $row['id'],
            (int) $row['obj_id'],
            (string) $row['module'],
            (string) $row['title'],
            (string) ($row['description'] ?? ''),
            (int) $row['sort'],
            (int) $row['created'],
            EventDate::normalize($row['event_date'] ?? null),
            (bool) ($row['is_online'] ?? true)
        );
    }
}
