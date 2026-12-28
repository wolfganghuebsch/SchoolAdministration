<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Schüler*innen › Fürs Sekretariat (user decision 2026-12-17): every
 * change by hand of a student record, per student and item (who, when,
 * old, new). Open changes are shown as their net result "value in the
 * school computer → new value"; "done" marks them as taken over. Nothing
 * is deleted automatically, only by hand (deleteDone).
 */
final class ChangeLog
{
    public const TABLE = 'xsa_school_change';

    /** How a change was closed. */
    public const DONE_OFFICE = 'office';
    /** The new list brought the same value. */
    public const DONE_LIST = 'list';
    /** The value of the new list was chosen. */
    public const DONE_FILE = 'file';
    /** The new list brought another value, the change by hand was kept (a new open change follows). */
    public const DONE_REPLACED = 'replaced';

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    public function record(int $studentId, string $item, string $old, string $new, int $userId): void
    {
        if (trim($old) === trim($new)) {
            return;
        }
        $this->db->insert(self::TABLE, [
            'id' => ['integer', (int) $this->db->nextId(self::TABLE)],
            'obj_id' => ['integer', $this->objId],
            'student_id' => ['integer', $studentId],
            'item' => ['text', mb_substr($item, 0, 200)],
            'old_value' => ['text', mb_substr(trim($old), 0, 4000)],
            'new_value' => ['text', mb_substr(trim($new), 0, 4000)],
            'user_id' => ['integer', $userId],
            'changed' => ['integer', time()],
            'done' => ['integer', 0],
            'done_by' => ['integer', 0],
            'done_how' => ['text', ''],
        ]);
    }

    /**
     * Net result of changes (rows in order of their id): per item the first
     * old and the last new value; an item changed back is left out.
     *
     * @param list<array{item: string, old: string, new: string, user: int, changed: int}> $rows
     * @return array<string, array{old: string, new: string, user: int, changed: int}>
     */
    public static function net(array $rows): array
    {
        $net = [];
        foreach ($rows as $r) {
            if (!isset($net[$r['item']])) {
                $net[$r['item']] = ['old' => $r['old'], 'new' => $r['new'], 'user' => $r['user'], 'changed' => $r['changed']];
                continue;
            }
            $net[$r['item']]['new'] = $r['new'];
            $net[$r['item']]['user'] = $r['user'];
            $net[$r['item']]['changed'] = $r['changed'];
        }
        return array_filter($net, static fn(array $n): bool => $n['old'] !== $n['new']);
    }

    /** @return array<int, array<string, array{old: string, new: string, user: int, changed: int}>> student id => item => open net change */
    public function open(): array
    {
        $byStudent = [];
        foreach ($this->rows('done = 0') as $r) {
            $byStudent[$r['student']][] = $r;
        }
        $open = [];
        foreach ($byStudent as $student => $rows) {
            $net = self::net($rows);
            if ($net !== []) {
                $open[$student] = $net;
            }
        }
        return $open;
    }

    /**
     * What was taken over into the school computer, newest first: one group
     * per student and time (discarded or replaced changes only in the history).
     *
     * @return list<array{student: int, done: int, by: int, how: string, items: array<string, array{old: string, new: string, user: int, changed: int}>}>
     */
    public function done(): array
    {
        $groups = [];
        foreach ($this->rows('done > 0') as $r) {
            if ($r['how'] !== self::DONE_OFFICE && $r['how'] !== self::DONE_LIST) {
                continue;
            }
            $groups[$r['student'] . '-' . $r['done']][] = $r;
        }
        $result = [];
        foreach ($groups as $rows) {
            $items = self::net($rows);
            if ($items === []) {
                continue;
            }
            $result[] = ['student' => $rows[0]['student'], 'done' => $rows[0]['done'], 'by' => $rows[0]['by'], 'how' => $rows[0]['how'], 'items' => $items];
        }
        usort($result, static fn(array $a, array $b): int => $b['done'] <=> $a['done']);
        return $result;
    }

    /** @return list<array{id: int, student: int, item: string, old: string, new: string, user: int, changed: int, done: int, by: int, how: string}> every change, newest first */
    public function history(): array
    {
        return array_reverse($this->rows('1 = 1'));
    }

    /** Marks the open changes of a student (or one item of them) as taken over. */
    public function markDone(int $studentId, string $how, int $userId, ?string $item = null): void
    {
        $where = 'obj_id = ' . $this->db->quote($this->objId, 'integer')
            . ' AND student_id = ' . $this->db->quote($studentId, 'integer') . ' AND done = 0';
        if ($item !== null) {
            $where .= ' AND item = ' . $this->db->quote($item, 'text');
        }
        $this->db->manipulate('UPDATE ' . self::TABLE . ' SET done = ' . $this->db->quote(time(), 'integer')
            . ', done_by = ' . $this->db->quote($userId, 'integer') . ', done_how = ' . $this->db->quote($how, 'text')
            . ' WHERE ' . $where);
    }

    /** "Verlauf löschen" (by hand only): the changes taken over; open ones stay. */
    public function deleteDone(): int
    {
        return (int) $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s AND done > 0', ['integer'], [$this->objId]);
    }

    /** Everything of the object (it is deleted). */
    public function deleteAll(): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
    }

    /** @return list<array{id: int, student: int, item: string, old: string, new: string, user: int, changed: int, done: int, by: int, how: string}> in order of id */
    private function rows(string $condition): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM ' . self::TABLE . ' WHERE obj_id = %s AND ' . $condition . ' ORDER BY id',
            ['integer'],
            [$this->objId]
        );
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'student' => (int) $row['student_id'],
                'item' => (string) $row['item'],
                'old' => (string) ($row['old_value'] ?? ''),
                'new' => (string) ($row['new_value'] ?? ''),
                'user' => (int) $row['user_id'],
                'changed' => (int) $row['changed'],
                'done' => (int) $row['done'],
                'by' => (int) $row['done_by'],
                'how' => (string) $row['done_how'],
            ];
        }
        return $rows;
    }
}
