<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;

/**
 * A class book (xsa_cb), its periods (xsa_cb_period), per day and block one
 * subject and content (xsa_cb_lesson) and per student the mark with a remark
 * (xsa_cb_mark). An hour counts once it is closed (xsa_cb_done). Days are text "Y-m-d", blocks the hours ("1-2").
 */
final class BookRepository
{
    public const MODE_SELECT = 'select';
    public const MODE_TAP = 'tap';
    public const DEFAULT_WEEKDAYS = [1, 2, 3, 4, 5];
    public const SUBJECT_LENGTH = 10;
    public const TEXT_LENGTH = 1000;
    /** Seconds: so long the author of an open hour enters, without a history */
    private const ENTERING = 4 * 3600;
    private const SAME_CHANGE = 600;
    public const NO_LESSON = ['subject' => '', 'content' => '', 'task' => '', 'due' => '', 'ass' => 0, 'exc' => 0, 'material' => []];
    private const TABLES = ['xsa_cb', 'xsa_cb_period', 'xsa_cb_lesson', 'xsa_cb_mark', 'xsa_cb_done', 'xsa_cb_log', 'xsa_cb_backup', 'xsa_cb_material', 'xsa_cb_shared', 'xsa_cb_plan'];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array{mode: string, weekdays: list<int>} */
    public function settings(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_cb WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        $days = $row ? array_values(array_filter(array_map('intval', explode(',', (string) $row['weekdays'])))) : [];
        return [
            'mode' => ($row['mode'] ?? '') === self::MODE_TAP ? self::MODE_TAP : self::MODE_SELECT,
            'weekdays' => $days !== [] ? $days : self::DEFAULT_WEEKDAYS,
        ];
    }

    /** @param list<int> $weekdays */
    public function saveSettings(int $entryId, string $mode, array $weekdays): void
    {
        $values = ['mode' => ['text', $mode === self::MODE_TAP ? self::MODE_TAP : self::MODE_SELECT], 'weekdays' => ['text', implode(',', $weekdays)]];
        // never replace(): it would reset the other columns (folder, exercise, share)
        if ($this->db->fetchAssoc($this->db->queryF('SELECT entry_id FROM xsa_cb WHERE entry_id = %s', ['integer'], [$entryId]))) {
            $this->db->update('xsa_cb', $values, ['entry_id' => ['integer', $entryId]]);
        } else {
            $this->db->insert('xsa_cb', ['entry_id' => ['integer', $entryId]] + $values);
        }
    }

    public function timetable(int $entryId): Timetable
    {
        $set = $this->db->queryF('SELECT plan FROM xsa_cb_plan WHERE entry_id = %s', ['integer'], [$entryId]);
        return Timetable::fromJson((string) ($this->db->fetchAssoc($set)['plan'] ?? ''));
    }

    public function saveTimetable(int $entryId, Timetable $timetable): void
    {
        $this->db->manipulateF('DELETE FROM xsa_cb_plan WHERE entry_id = %s', ['integer'], [$entryId]);
        if (!$timetable->isEmpty()) {
            $this->db->insert('xsa_cb_plan', ['entry_id' => ['integer', $entryId], 'plan' => ['clob', $timetable->toJson()]]);
        }
    }

    /** @return list<array{from: string, to: string}> in order */
    public function periods(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_cb_period WHERE entry_id = %s ORDER BY date_from, date_to', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['from' => (string) $row['date_from'], 'to' => (string) $row['date_to']];
        }
        return $list;
    }

    /** @param list<array{from: string, to: string}> $periods */
    public function savePeriods(int $entryId, array $periods): void
    {
        $this->db->manipulateF('DELETE FROM xsa_cb_period WHERE entry_id = %s', ['integer'], [$entryId]);
        foreach ($periods as $p) {
            $this->db->replace('xsa_cb_period', [
                'entry_id' => ['integer', $entryId],
                'date_from' => ['text', $p['from']],
                'date_to' => ['text', $p['to']],
            ], []);
        }
    }

    public function plan(int $entryId): Plan
    {
        return new Plan($this->periods($entryId), $this->settings($entryId)['weekdays'], $this->usedDays($entryId));
    }

    /** @return list<string> days with entries */
    public function usedDays(int $entryId): array
    {
        $days = [];
        foreach (['xsa_cb_lesson', 'xsa_cb_mark', 'xsa_cb_material'] as $table) {
            $set = $this->db->queryF('SELECT DISTINCT day FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
            while ($row = $this->db->fetchAssoc($set)) {
                $days[(string) $row['day']] = true;
            }
        }
        ksort($days);
        return array_map('strval', array_keys($days));
    }

    /** @return array<string, array<string, array{subject: string, content: string, task: string, due: string, ass: int, exc: int, material: list<array{id: int, ref: int, sub: int, title: string}>}>> day => block => lesson */
    public function lessons(int $entryId, string $from, string $to): array
    {
        $set = $this->db->queryF(
            'SELECT l.*, a.id exc_id, a.title exc_title, a.time_stamp exc_due FROM xsa_cb_lesson l LEFT JOIN exc_assignment a ON a.id = l.ass_id'
            . ' WHERE l.entry_id = %s AND l.day >= %s AND l.day <= %s',
            ['integer', 'text', 'text'],
            [$entryId, $from, $to]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            // a task of an exercise is always as it stands there now; the stored text is for when it is deleted
            $live = $row['exc_id'] !== null;
            $list[(string) $row['day']][(string) $row['block']] = [
                'subject' => (string) $row['subject'], 'content' => (string) $row['content'],
                'task' => (string) $row[$live ? 'exc_title' : 'task'], 'due' => $live ? ExerciseTask::due($row['exc_due']) : (string) $row['due'],
                'ass' => (int) $row['ass_id'], 'exc' => (int) $row['exc_ref'],
            ] + self::NO_LESSON;
        }
        $set = $this->db->queryF(
            'SELECT * FROM xsa_cb_material WHERE entry_id = %s AND day >= %s AND day <= %s ORDER BY id',
            ['integer', 'text', 'text'],
            [$entryId, $from, $to]
        );
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(string) $row['day']][(string) $row['block']] ??= self::NO_LESSON;
            $list[(string) $row['day']][(string) $row['block']]['material'][] = ['id' => (int) $row['id'], 'ref' => (int) $row['ref_id'], 'sub' => (int) $row['sub_id'], 'title' => (string) $row['title']];
        }
        return $list;
    }

    /**
     * What this hour probably has: from the timetable, else the subject of the same lesson of the weeks before.
     *
     * @return array{subject: string, content: string, planned: bool} empty if nothing is known about it
     */
    public function propose(int $entryId, string $day, string $block): array
    {
        $planned = $this->timetable($entryId)->of($day, $block);
        return $planned['subject'] !== ''
            ? $planned + ['planned' => true]
            : ['subject' => $this->guessSubject($entryId, $day, $block), 'content' => $planned['content'], 'planned' => false];
    }

    private function guessSubject(int $entryId, string $day, string $block): string
    {
        $set = $this->db->queryF(
            'SELECT day, block, subject FROM xsa_cb_lesson WHERE entry_id = %s AND day >= %s AND day <= %s',
            ['integer', 'text', 'text'],
            [$entryId, Plan::add($day, -365), Plan::add($day, 28)]
        );
        $subjects = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $subjects[(string) $row['day']][(string) $row['block']] = (string) $row['subject'];
        }
        return (new SubjectGuess($subjects))->of($day, $block);
    }

    /** Material of an hour: always an ILIAS object or one page of it ($sub), only its reference (and the title, if it is deleted one day) is stored. */
    public function addMaterial(int $entryId, string $day, string $block, int $refId, int $sub, string $title, int $userId): void
    {
        $this->db->insert('xsa_cb_material', [
            'id' => ['integer', $this->db->nextId('xsa_cb_material')],
            'entry_id' => ['integer', $entryId],
            'day' => ['text', $day],
            'block' => ['text', $block],
            'ref_id' => ['integer', $refId],
            'sub_id' => ['integer', $sub],
            'title' => ['text', mb_substr($title, 0, 250)],
            'changed' => ['integer', time()],
            'changed_by' => ['integer', $userId],
        ]);
    }

    /** What this person added to hours last, in all class books, newest first, everything once. @return list<array{ref: int, sub: int}> */
    public function recentMaterial(int $userId, int $limit): array
    {
        $this->db->setLimit($limit);
        $set = $this->db->queryF('SELECT ref_id, sub_id, MAX(id) newest FROM xsa_cb_material WHERE changed_by = %s GROUP BY ref_id, sub_id ORDER BY newest DESC', ['integer'], [$userId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['ref' => (int) $row['ref_id'], 'sub' => (int) $row['sub_id']];
        }
        return $list;
    }

    /** Takes it out of the hour, the ILIAS object stays. */
    public function removeMaterial(int $entryId, int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_cb_material WHERE entry_id = %s AND id = %s', ['integer', 'integer'], [$entryId, $id]);
    }

    /** Folder of the group for files uploaded here, 0: none yet. */
    public function folder(int $entryId): int
    {
        $set = $this->db->queryF('SELECT folder_ref FROM xsa_cb WHERE entry_id = %s', ['integer'], [$entryId]);
        return (int) ($this->db->fetchAssoc($set)['folder_ref'] ?? 0);
    }

    public function saveFolder(int $entryId, int $refId): void
    {
        $this->db->manipulateF('UPDATE xsa_cb SET folder_ref = %s WHERE entry_id = %s', ['integer', 'integer'], [$refId, $entryId]);
    }

    /**
     * An empty lesson is deleted.
     *
     * @param array{subject?: string, content?: string, task?: string, due?: string, ass?: int, exc?: int} $lesson without the material
     */
    public function saveLesson(int $entryId, string $day, string $block, array $lesson, int $userId): void
    {
        $lesson += self::NO_LESSON;
        if ($lesson['subject'] . $lesson['content'] . $lesson['task'] . $lesson['due'] === '' && $lesson['ass'] === 0) {
            $this->db->manipulateF(
                'DELETE FROM xsa_cb_lesson WHERE entry_id = %s AND day = %s AND block = %s',
                ['integer', 'text', 'text'],
                [$entryId, $day, $block]
            );
            return;
        }
        $this->db->replace('xsa_cb_lesson', [
            'entry_id' => ['integer', $entryId],
            'day' => ['text', $day],
            'block' => ['text', $block],
        ], [
            'subject' => ['text', mb_substr($lesson['subject'], 0, self::SUBJECT_LENGTH)],
            'content' => ['text', mb_substr($lesson['content'], 0, self::TEXT_LENGTH)],
            'task' => ['text', mb_substr($lesson['task'], 0, self::TEXT_LENGTH)],
            'due' => ['text', $lesson['due']],
            'ass_id' => ['integer', $lesson['ass']],
            'exc_ref' => ['integer', $lesson['exc']],
            'changed' => ['integer', time()],
            'changed_by' => ['integer', $userId],
        ]);
    }

    /** @return array<string, array<string, array<int, array{mark: string, minutes: int, note: string, excuse: string}>>> day => block => student id => mark */
    public function marks(int $entryId, string $from, string $to): array
    {
        $set = $this->db->queryF(
            'SELECT * FROM xsa_cb_mark WHERE entry_id = %s AND day >= %s AND day <= %s',
            ['integer', 'text', 'text'],
            [$entryId, $from, $to]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(string) $row['day']][(string) $row['block']][(int) $row['student_id']] = [
                'mark' => (string) $row['mark'],
                'minutes' => (int) $row['minutes'],
                'note' => (string) $row['note'],
                'excuse' => (string) $row['excuse'],
            ];
        }
        return $list;
    }

    /** @return array<int, true> students whose last mark before this block is "I" */
    public function ignoredBefore(int $entryId, string $day, string $block): array
    {
        $set = $this->db->queryF(
            'SELECT student_id, day, block, mark FROM xsa_cb_mark WHERE entry_id = %s AND day <= %s AND mark <> %s AND student_id IN'
            . ' (SELECT student_id FROM xsa_cb_mark WHERE entry_id = %s AND mark = %s)',
            ['integer', 'text', 'text', 'integer', 'text'],
            [$entryId, $day, '', $entryId, Marks::IGNORED]
        );
        $last = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $id = (int) $row['student_id'];
            $at = [(string) $row['day'], (int) $row['block']];
            if ($at < [$day, (int) $block] && $at > ($last[$id]['at'] ?? ['', 0])) {
                $last[$id] = ['at' => $at, 'mark' => (string) $row['mark']];
            }
        }
        return array_map(static fn(): bool => true, array_filter($last, static fn(array $l): bool => $l['mark'] === Marks::IGNORED));
    }

    /** Without a mark and a remark the row is deleted. @param string $excuse E, A or U of a late arrival */
    public function saveMark(int $entryId, string $day, string $block, int $studentId, string $mark, int $minutes, string $note, int $userId, string $excuse = ''): void
    {
        if ($mark === '' && $note === '') {
            $this->db->manipulateF(
                'DELETE FROM xsa_cb_mark WHERE entry_id = %s AND day = %s AND block = %s AND student_id = %s',
                ['integer', 'text', 'text', 'integer'],
                [$entryId, $day, $block, $studentId]
            );
            return;
        }
        $this->db->replace('xsa_cb_mark', [
            'entry_id' => ['integer', $entryId],
            'day' => ['text', $day],
            'block' => ['text', $block],
            'student_id' => ['integer', $studentId],
        ], [
            'mark' => ['text', $mark],
            'minutes' => ['integer', $mark === Marks::LATE ? $minutes : 0],
            'note' => ['text', mb_substr($note, 0, self::TEXT_LENGTH)],
            'excuse' => ['text', $mark === Marks::LATE ? $excuse : ''],
            'changed' => ['integer', time()],
            'changed_by' => ['integer', $userId],
        ]);
    }

    /** @return array<string, array<string, true>> day => block, the hours closed */
    public function closed(int $entryId, string $from, string $to): array
    {
        $set = $this->db->queryF(
            'SELECT day, block FROM xsa_cb_done WHERE entry_id = %s AND day >= %s AND day <= %s AND closed > 0',
            ['integer', 'text', 'text'],
            [$entryId, $from, $to]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(string) $row['day']][(string) $row['block']] = true;
        }
        return $list;
    }

    public function close(int $entryId, string $day, string $block, int $userId): void
    {
        $this->enter($entryId, $day, $block, $userId);
        $this->setClosed($entryId, $day, $block, time(), $userId);
    }

    public function reopen(int $entryId, string $day, string $block): void
    {
        $this->setClosed($entryId, $day, $block, 0, 0);
    }

    private function setClosed(int $entryId, string $day, string $block, int $time, int $userId): void
    {
        $this->db->manipulateF(
            'UPDATE xsa_cb_done SET closed = %s, closed_by = %s WHERE entry_id = %s AND day = %s AND block = %s',
            ['integer', 'integer', 'integer', 'text', 'text'],
            [$time, $userId, $entryId, $day, $block]
        );
    }

    /** The first entry of an hour: who makes it stays its author, whoever changes something later. */
    public function enter(int $entryId, string $day, string $block, int $userId): void
    {
        if (!isset($this->authors($entryId, $day, $day)[$day][$block])) {
            $this->db->insert('xsa_cb_done', [
                'entry_id' => ['integer', $entryId],
                'day' => ['text', $day],
                'block' => ['text', $block],
                'entered' => ['integer', time()],
                'entered_by' => ['integer', $userId],
            ]);
        }
    }

    /** Nothing entered any more: no author. */
    public function forget(int $entryId, string $day, string $block): void
    {
        $this->db->manipulateF('DELETE FROM xsa_cb_done WHERE entry_id = %s AND day = %s AND block = %s', ['integer', 'text', 'text'], [$entryId, $day, $block]);
    }

    /** @return array<string, array<string, array{user: int, time: int}>> day => block => who made the entries */
    public function authors(int $entryId, string $from, string $to): array
    {
        $set = $this->db->queryF(
            'SELECT day, block, entered, entered_by FROM xsa_cb_done WHERE entry_id = %s AND day >= %s AND day <= %s',
            ['integer', 'text', 'text'],
            [$entryId, $from, $to]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(string) $row['day']][(string) $row['block']] = ['user' => (int) $row['entered_by'], 'time' => (int) $row['entered']];
        }
        return $list;
    }

    /**
     * One change for the history. What the author corrects while the hour is
     * still being entered is no change. The same person changing the same
     * thing again within ten minutes (the page saves by itself) is one change.
     *
     * @param int $studentId 0: something of the whole hour
     * @param string $field mark, note, subject, content, task, due or material
     */
    public function log(int $entryId, string $day, string $block, int $studentId, string $field, string $old, string $new, int $userId): void
    {
        $now = time();
        $author = $this->authors($entryId, $day, $day)[$day][$block] ?? null;
        if ($old === $new || $author === null
            || $author['user'] === $userId && !isset($this->closed($entryId, $day, $day)[$day][$block]) && $now - $author['time'] < self::ENTERING) {
            return;
        }
        $this->db->setLimit(1);
        $last = $this->db->fetchAssoc($this->db->queryF(
            'SELECT * FROM xsa_cb_log WHERE entry_id = %s AND day = %s AND block = %s AND student_id = %s AND field = %s ORDER BY id DESC',
            ['integer', 'text', 'text', 'integer', 'text'],
            [$entryId, $day, $block, $studentId, $field]
        ));
        if ($last && (int) $last['changed_by'] === $userId && $now - (int) $last['changed'] < self::SAME_CHANGE) {
            if ((string) $last['old_value'] === $new) {
                $this->db->manipulateF('DELETE FROM xsa_cb_log WHERE id = %s', ['integer'], [(int) $last['id']]);
            } else {
                $this->db->update('xsa_cb_log', ['new_value' => ['text', $new], 'changed' => ['integer', $now]], ['id' => ['integer', (int) $last['id']]]);
            }
            return;
        }
        $this->db->insert('xsa_cb_log', [
            'id' => ['integer', $this->db->nextId('xsa_cb_log')],
            'entry_id' => ['integer', $entryId],
            'day' => ['text', $day],
            'block' => ['text', $block],
            'student_id' => ['integer', $studentId],
            'field' => ['text', $field],
            'old_value' => ['text', $old],
            'new_value' => ['text', $new],
            'changed' => ['integer', $now],
            'changed_by' => ['integer', $userId],
        ]);
    }

    /** @return list<array{block: string, student: int, field: string, old: string, new: string, time: int, user: int}> the changes of a day, newest first */
    public function changes(int $entryId, string $day): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_cb_log WHERE entry_id = %s AND day = %s ORDER BY changed DESC, id DESC', ['integer', 'text'], [$entryId, $day]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['block' => (string) $row['block'], 'student' => (int) $row['student_id'], 'field' => (string) $row['field'], 'old' => (string) $row['old_value'],
                'new' => (string) $row['new_value'], 'time' => (int) $row['changed'], 'user' => (int) $row['changed_by']];
        }
        return $list;
    }

    /** @return array<string, list<array{block: string, student: int, field: string, old: string, new: string, time: int, user: int}>> day => its changes, newest first */
    public function allChanges(int $entryId): array
    {
        $set = $this->db->queryF('SELECT DISTINCT day FROM xsa_cb_log WHERE entry_id = %s ORDER BY day', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(string) $row['day']] = $this->changes($entryId, (string) $row['day']);
        }
        return $list;
    }

    /** When anything was entered or changed last, 0: nothing entered. */
    public function lastChange(int $entryId): int
    {
        $last = 0;
        foreach (['xsa_cb_lesson' => 'changed', 'xsa_cb_mark' => 'changed', 'xsa_cb_material' => 'changed', 'xsa_cb_log' => 'changed', 'xsa_cb_done' => 'closed'] as $table => $column) {
            $set = $this->db->queryF('SELECT MAX(' . $column . ') last FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
            $last = max($last, (int) ($this->db->fetchAssoc($set)['last'] ?? 0));
        }
        return $last;
    }

    /** @return list<array{0: string, 1: string}> [day, block] with marks but not closed, before a day */
    public function openHours(int $entryId, string $before): array
    {
        $set = $this->db->queryF(
            'SELECT DISTINCT m.day, m.block FROM xsa_cb_mark m LEFT JOIN xsa_cb_done d ON d.entry_id = m.entry_id AND d.day = m.day AND d.block = m.block AND d.closed > 0'
            . ' WHERE m.entry_id = %s AND m.day < %s AND m.mark <> %s AND d.entry_id IS NULL ORDER BY m.day, m.block',
            ['integer', 'text', 'text'],
            [$entryId, $before, '']
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = [(string) $row['day'], (string) $row['block']];
        }
        return $list;
    }

    /** @return list<array{entry: int, day: string, block: string, student: int, note: string, changed: int}> every absence still open, of all class books */
    public function openMarks(): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_cb_mark WHERE mark = %s ORDER BY entry_id, day, block', ['text'], [Marks::OPEN]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['entry' => (int) $row['entry_id'], 'day' => (string) $row['day'], 'block' => (string) $row['block'], 'student' => (int) $row['student_id'],
                'note' => (string) $row['note'], 'changed' => (int) $row['changed']];
        }
        return $list;
    }

    /** Absences still marked "F" (open). */
    public function countOpen(int $entryId): int
    {
        $set = $this->db->queryF('SELECT COUNT(*) n FROM xsa_cb_mark WHERE entry_id = %s AND mark = %s', ['integer', 'text'], [$entryId, Marks::OPEN]);
        return (int) ($this->db->fetchAssoc($set)['n'] ?? 0);
    }

    /** @return array<int, array<int, string>> object id => entry id => end of its last period */
    public function lastDays(): array
    {
        $set = $this->db->query(
            'SELECT e.obj_id, e.id, MAX(p.date_to) last FROM xsa_entry e JOIN xsa_cb_period p ON p.entry_id = e.id GROUP BY e.obj_id, e.id'
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['obj_id']][(int) $row['id']] = (string) $row['last'];
        }
        return $list;
    }

    public function delete(int $entryId): void
    {
        foreach (self::TABLES as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }
}
