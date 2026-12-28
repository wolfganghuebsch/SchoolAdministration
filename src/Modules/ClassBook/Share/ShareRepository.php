<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Share;

/**
 * What a class book has written into ILIAS for the class: per hour the news
 * item and the assignment (xsa_cb_shared), per book the exercise
 * (xsa_cb.exc_ref). Only references, the content belongs to ILIAS.
 */
final class ShareRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** The switch of the class book ("Einrichten"), on by default. */
    public function isOn(int $entryId): bool
    {
        return (int) ($this->book($entryId)['share'] ?? 1) === 1;
    }

    public function saveOn(int $entryId, bool $on): void
    {
        $this->db->manipulateF('UPDATE xsa_cb SET share = %s WHERE entry_id = %s', ['integer', 'integer'], [(int) $on, $entryId]);
    }

    /** Ref id of the exercise with the tasks, 0: none yet. */
    public function exercise(int $entryId): int
    {
        return (int) ($this->book($entryId)['exc_ref'] ?? 0);
    }

    public function saveExercise(int $entryId, int $refId): void
    {
        $this->db->manipulateF('UPDATE xsa_cb SET exc_ref = %s WHERE entry_id = %s', ['integer', 'integer'], [$refId, $entryId]);
    }

    /** @return array<string, mixed> */
    private function book(int $entryId): array
    {
        return $this->db->fetchAssoc($this->db->queryF('SELECT share, exc_ref FROM xsa_cb WHERE entry_id = %s', ['integer'], [$entryId])) ?? [];
    }

    /** @return array{news: int, task: int, hash: string}|null null: this hour was never shown to the class */
    public function hour(int $entryId, string $day, string $block): ?array
    {
        $row = $this->db->fetchAssoc($this->db->queryF(
            'SELECT * FROM xsa_cb_shared WHERE entry_id = %s AND day = %s AND block = %s',
            ['integer', 'text', 'text'],
            [$entryId, $day, $block]
        ));
        return $row ? ['news' => (int) $row['news_id'], 'task' => (int) $row['ass_id'], 'hash' => (string) $row['hash']] : null;
    }

    public function saveHour(int $entryId, string $day, string $block, int $newsId, int $taskId, string $hash): void
    {
        $this->db->replace('xsa_cb_shared', [
            'entry_id' => ['integer', $entryId],
            'day' => ['text', $day],
            'block' => ['text', $block],
        ], [
            'news_id' => ['integer', $newsId],
            'ass_id' => ['integer', $taskId],
            'hash' => ['text', $hash],
        ]);
    }

    /** @return list<array{0: string, 1: string}> [day, block] shown to the class without a To-Do */
    public function withoutTask(int $entryId): array
    {
        $set = $this->db->queryF('SELECT day, block FROM xsa_cb_shared WHERE entry_id = %s AND ass_id = 0 ORDER BY day, block', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = [(string) $row['day'], (string) $row['block']];
        }
        return $list;
    }

    /** Is this assignment one of a class book? */
    public function isTask(int $assignmentId): bool
    {
        return $this->db->fetchAssoc($this->db->queryF('SELECT entry_id FROM xsa_cb_shared WHERE ass_id = %s', ['integer'], [$assignmentId])) !== null;
    }

    /** @return array<int, array{obj: int, exercise: int}> entry id => object and exercise, of all class books with one */
    public function exercises(): array
    {
        $set = $this->db->query('SELECT b.entry_id, b.exc_ref, e.obj_id FROM xsa_cb b JOIN xsa_entry e ON e.id = b.entry_id WHERE b.exc_ref > 0');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['entry_id']] = ['obj' => (int) $row['obj_id'], 'exercise' => (int) $row['exc_ref']];
        }
        return $list;
    }
}
