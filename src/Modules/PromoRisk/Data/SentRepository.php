<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use ILIAS\ResourceStorage\Services as ResourceStorage;

/**
 * The letters as sent (table xsa_pr_sent): one file per group and
 * "Als verschickt markieren", so what went out stays the same after later
 * changes. Locked: no deleting by hand, only with the entry (user decision
 * 2026-12-16); download only through the plugin with the access check.
 */
final class SentRepository
{
    private const TABLE = 'xsa_pr_sent';

    public function __construct(private readonly \ilDBInterface $db, private readonly ResourceStorage $irss)
    {
    }

    public function add(int $entryId, string $group, string $bytes, string $fileName, int $letters, int $userId): void
    {
        $rid = $this->irss->manage()->stream(\ILIAS\Filesystem\Stream\Streams::ofString($bytes), new SentStakeholder(), $fileName)->serialize();
        $this->db->insert(self::TABLE, [
            'id' => ['integer', (int) $this->db->nextId(self::TABLE)],
            'entry_id' => ['integer', $entryId],
            'grp' => ['text', $group],
            'rid' => ['text', $rid],
            'file_name' => ['text', mb_substr($fileName, 0, 255)],
            'letters' => ['integer', $letters],
            'created' => ['integer', time()],
            'created_by' => ['integer', $userId],
        ]);
    }

    /** @return list<array{id: int, group: string, rid: string, file_name: string, letters: int, created: int, created_by: int}> newest first */
    public function forEntry(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY created DESC, id DESC', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = [
                'id' => (int) $row['id'],
                'group' => (string) $row['grp'],
                'rid' => (string) $row['rid'],
                'file_name' => (string) $row['file_name'],
                'letters' => (int) $row['letters'],
                'created' => (int) $row['created'],
                'created_by' => (int) $row['created_by'],
            ];
        }
        return $list;
    }

    public function deliver(int $entryId, int $id): void
    {
        foreach ($this->forEntry($entryId) as $sent) {
            $rid = $sent['id'] === $id ? $this->irss->manage()->find($sent['rid']) : null;
            if ($rid !== null) {
                $this->irss->consume()->download($rid)->overrideFileName($sent['file_name'])->run();
            }
        }
    }

    /** Only with the entry (deleted by hand or by the retention). */
    public function deleteForEntry(int $entryId): void
    {
        foreach ($this->forEntry($entryId) as $sent) {
            $rid = $sent['rid'] !== '' ? $this->irss->manage()->find($sent['rid']) : null;
            if ($rid !== null) {
                $this->irss->manage()->remove($rid, new SentStakeholder());
            }
        }
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
