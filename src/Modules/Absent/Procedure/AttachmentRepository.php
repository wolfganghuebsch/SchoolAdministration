<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use ILIAS\ResourceStorage\Services as ResourceStorage;

/**
 * Files attached to a step, letter or note of a procedure. The bytes live
 * in the ILIAS resource storage; they are removed with their entry, their
 * procedure or their class.
 */
final class AttachmentRepository
{
    private const TABLE = 'xsa_abs_attachment';
    /** Largest file accepted (10 MB). */
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** File types accepted (documents, scans, photos). */
    public const SUFFIXES = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'heic', 'doc', 'docx', 'odt', 'rtf', 'txt'];

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly ResourceStorage $irss
    ) {
    }

    /** @return list<array{id: int, case_id: int, letter_id: int, rid: string, title: string, size: int, created: int}> */
    public function forLetter(int $letterId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE letter_id = %s ORDER BY created, id', ['integer'], [$letterId]);
        return $this->rows($set);
    }

    /** @return array<int, list<string>> letter id => file names of a procedure */
    public function namesByLetter(int $caseId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE case_id = %s ORDER BY created, id', ['integer'], [$caseId]);
        $names = [];
        foreach ($this->rows($set) as $a) {
            $names[$a['letter_id']][] = $a['title'];
        }
        return $names;
    }

    /** @return array{id: int, case_id: int, letter_id: int, rid: string, title: string, size: int, created: int, locked: bool}|null */
    public function get(int $id): ?array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        return $this->rows($set)[0] ?? null;
    }

    /** A file the plugin made itself (e.g. the letter as sent) attached to an entry. */
    public function addBytes(int $caseId, int $letterId, string $bytes, string $title, int $userId): int
    {
        $rid = $this->irss->manage()->stream(
            \ILIAS\Filesystem\Stream\Streams::ofString($bytes),
            new AttachmentStakeholder(),
            $title
        )->serialize();
        $id = (int) $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', $id],
            'case_id' => ['integer', $caseId],
            'letter_id' => ['integer', $letterId],
            'rid' => ['text', $rid],
            'title' => ['text', mb_substr($title, 0, 255)],
            'size' => ['integer', strlen($bytes)],
            'created' => ['integer', time()],
            'created_by' => ['integer', $userId],
            'locked' => ['integer', 1],
        ]);
        return $id;
    }

    /** Type and size accepted for an attachment. */
    public static function allowed(string $title, int $size): bool
    {
        return $size > 0 && $size <= self::MAX_BYTES
            && in_array(strtolower(pathinfo($title, PATHINFO_EXTENSION)), self::SUFFIXES, true);
    }

    /** A file uploaded in a form that is not saved yet (no entry). */
    public function addPending(string $rid, string $title, int $size, int $userId): void
    {
        $this->db->insert(self::TABLE, [
            'id' => ['integer', (int) $this->db->nextId(self::TABLE)],
            'case_id' => ['integer', 0],
            'letter_id' => ['integer', 0],
            'rid' => ['text', $rid],
            'title' => ['text', mb_substr($title, 0, 255)],
            'size' => ['integer', $size],
            'created' => ['integer', time()],
            'created_by' => ['integer', $userId],
        ]);
    }

    /** @return array{id: int, case_id: int, letter_id: int, rid: string, title: string, size: int, created: int}|null a pending upload of this user */
    public function pending(string $rid, int $userId): ?array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE rid = %s AND letter_id = 0 AND created_by = %s',
            ['text', 'integer'],
            [$rid, $userId]
        );
        return $this->rows($set)[0] ?? null;
    }

    /**
     * Gives the pending uploads of a saved form to their entry. Only the
     * uploading user's own files; anything else is ignored.
     *
     * @param list<string> $rids
     */
    public function claim(array $rids, int $caseId, int $letterId, int $userId): void
    {
        foreach ($rids as $rid) {
            $pending = $this->pending((string) $rid, $userId);
            if ($pending === null) {
                continue;
            }
            $this->db->update(self::TABLE, [
                'case_id' => ['integer', $caseId],
                'letter_id' => ['integer', $letterId],
                'created' => ['integer', time()],
            ], ['id' => ['integer', $pending['id']]]);
        }
    }

    /** Uploads of forms never saved: removed after a day. */
    public function purgePending(int $age = 86400): void
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE letter_id = 0 AND created < %s', ['integer'], [time() - $age]);
        foreach ($this->rows($set) as $a) {
            $this->delete($a);
        }
    }

    public function deliver(array $attachment): void
    {
        $id = $this->irss->manage()->find($attachment['rid']);
        if ($id !== null) {
            $this->irss->consume()->download($id)->overrideFileName($attachment['title'])->run();
        }
    }

    public function delete(array $attachment): void
    {
        $this->removeResource($attachment['rid']);
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$attachment['id']]);
    }

    public function deleteForLetter(int $letterId): void
    {
        foreach ($this->forLetter($letterId) as $a) {
            $this->delete($a);
        }
    }

    public function deleteForCase(int $caseId): void
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE case_id = %s', ['integer'], [$caseId]);
        foreach ($this->rows($set) as $a) {
            $this->delete($a);
        }
    }

    /** Every attachment of every procedure of a class (the class is deleted). */
    public function deleteForClass(int $entryId): void
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE case_id IN (SELECT id FROM xsa_abs_case WHERE entry_id = %s)',
            ['integer'],
            [$entryId]
        );
        foreach ($this->rows($set) as $a) {
            $this->delete($a);
        }
    }

    private function removeResource(string $rid): void
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        if ($id !== null) {
            $this->irss->manage()->remove($id, new AttachmentStakeholder());
        }
    }

    /** @return list<array{id: int, case_id: int, letter_id: int, rid: string, title: string, size: int, created: int}> */
    private function rows(\ilDBStatement $set): array
    {
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[] = [
                'id' => (int) $row['id'],
                'case_id' => (int) $row['case_id'],
                'letter_id' => (int) $row['letter_id'],
                'rid' => (string) $row['rid'],
                'title' => (string) $row['title'],
                'size' => (int) $row['size'],
                'created' => (int) $row['created'],
                // made by the plugin (the letter as sent): not deleted by hand
                'locked' => (bool) ($row['locked'] ?? 0),
            ];
        }
        return $all;
    }
}
