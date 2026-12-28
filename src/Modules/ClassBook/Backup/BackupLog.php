<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

/** When a person got the last backup of a class book, by mail and by download (xsa_cb_backup, deleted with the class book). */
final class BackupLog
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, array{sent: int, saved: int}> user id => times, 0: never */
    public function of(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_cb_backup WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['user_id']] = ['sent' => (int) $row['sent'], 'saved' => (int) $row['saved']];
        }
        return $list;
    }

    /** The newest backup anybody has of a class book. */
    public function newest(int $entryId): int
    {
        return max(0, ...array_map(static fn(array $l): int => max($l), array_values($this->of($entryId))));
    }

    /** @param 'sent'|'saved' $how */
    public function note(int $entryId, int $userId, string $how, int $time): void
    {
        $now = $this->of($entryId)[$userId] ?? ['sent' => 0, 'saved' => 0];
        $now[$how] = $time;
        $this->db->replace('xsa_cb_backup', ['entry_id' => ['integer', $entryId], 'user_id' => ['integer', $userId]], [
            'sent' => ['integer', $now['sent']],
            'saved' => ['integer', $now['saved']],
        ]);
    }
}
