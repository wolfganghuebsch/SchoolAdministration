<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Data protection of the central class lists (daily, in the data protection
 * cron, always): a class list not updated for the period of the module
 * Absentismus ("classes without activity", default 730 days) is deleted
 * with all its students and their filed letters. Not while the object has
 * a class book: its names come from the list.
 */
final class ClassListRetention
{
    public function __construct(private readonly \ilDBInterface $db, private readonly int $keepDays, private readonly ?\ILIAS\ResourceStorage\Services $irss = null)
    {
    }

    /** @return list<array{id: int, obj_id: int}> */
    public function due(?int $now = null): array
    {
        $limit = ($now ?? time()) - max(1, $this->keepDays) * 86400;
        $set = $this->db->queryF(
            'SELECT id, obj_id FROM ' . ClassListRepository::CLASSES . ' WHERE updated > 0 AND updated < %s'
            // a class with a class book is in use, and the book needs the names: first the class book goes (its own retention)
            . ' AND obj_id NOT IN (SELECT e.obj_id FROM xsa_entry e JOIN xsa_cb_period p ON p.entry_id = e.id)',
            ['integer'],
            [$limit]
        );
        $due = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $due[] = ['id' => (int) $row['id'], 'obj_id' => (int) $row['obj_id']];
        }
        return $due;
    }

    /** @return int deleted class lists */
    public function run(?int $now = null): int
    {
        $count = 0;
        foreach ($this->due($now) as $class) {
            if ($this->irss !== null) {
                (new FiledLetters($this->db, $this->irss, $class['obj_id']))->deleteAll();
            }
            (new ClassListRepository($this->db, $class['obj_id']))->deleteClass($class['id']);
            $count++;
        }
        return $count;
    }
}
