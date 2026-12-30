<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;
use SchoolAdministration\Modules\Submissions\Data\OpenItems;

/**
 * Everything the person logged in has to do, each thing once (user decision
 * 2026-12-29, "alles in einer Liste"): to-dos from teachers, tasks of the
 * class books and all other ILIAS exercises (what the core block "To-Dos"
 * shows), the ones for this person alone, the Klassengeschäfte and the learning
 * pages of another plugin (PageTodos, with "url" and a text as id). Only reads, only the own things.
 *
 * @phpstan-type Item array{kind: 'task'|'person'|'matter'|'page', id: int, title: string, due: string, from: string, by: string, ref: int, sub: int, exc: int, done: bool, late: bool, tick: bool, sheet: bool, missing: list<string>}
 */
final class OwnTodos
{
    /** What is over or done stays this long. */
    public const DAYS = 14;

    /** @var array<int, list<Item>> per request */
    private static array $cache = [];

    /** @return list<Item> open first, by date */
    public static function forUser(\ilDBInterface $db, int $userId): array
    {
        if ($userId <= 0 || $userId === ANONYMOUS_USER_ID) {
            return [];
        }
        return self::$cache[$userId] ??= self::sort([...self::tasks($db, $userId), ...self::personal($db, $userId), ...self::matters($db, $userId), ...PageTodos::ofUser($userId)]);
    }

    public static function countOpen(\ilDBInterface $db, int $userId): int
    {
        return count(array_filter(self::forUser($db, $userId), static fn(array $i): bool => !$i['done']));
    }

    /** Somebody of a class with the plugin: the button stays also when nothing is open. */
    public static function isInClass(\ilDBInterface $db, int $userId): bool
    {
        if ($userId <= 0 || $userId === ANONYMOUS_USER_ID) {
            return false;
        }
        $own = array_map('intval', \ilParticipants::_getMembershipByType($userId, ['grp', 'crs']));
        if ($own === []) {
            return false;
        }
        $db->setLimit(1);
        $set = $db->query('SELECT r.ref_id FROM object_reference r WHERE r.deleted IS NULL AND ' . $db->in('r.obj_id', $own, false, 'integer')
            . ' AND (EXISTS (SELECT 1 FROM ' . GroupLink::TABLE . ' l WHERE l.grp_ref_id = r.ref_id) OR EXISTS (SELECT 1 FROM xsa_todo_exc e WHERE e.grp_ref_id = r.ref_id))');
        return $db->fetchAssoc($set) !== null;
    }

    /** @param list<Item> $items @return list<Item> */
    public static function sort(array $items): array
    {
        usort($items, static fn(array $a, array $b): int => [$a['done'], $a['due'] === '', $a['due'], $a['title']] <=> [$b['done'], $b['due'] === '', $b['due'], $b['title']]);
        return $items;
    }

    /**
     * Is an assignment shown?
     *
     * @param bool $ours   the plugin made it: it can be ticked after the date too
     * @param bool $submit ILIAS still takes something
     * @param ?int $done   time of the submission, null: none
     */
    public static function isShown(bool $ours, bool $submit, ?int $done, string $due, int $now): bool
    {
        $from = $now - self::DAYS * 86400;
        if ($done !== null) {
            return $done >= $from || $due !== '' && $due >= date('Y-m-d', $now);
        }
        return $submit || $ours && $due !== '' && $due >= date('Y-m-d', $from);
    }

    /** @return list<Item> */
    private static function tasks(\ilDBInterface $db, int $userId): array
    {
        $exercises = (new \ilExcMemberRepository())->getExerciseIdsOfUser($userId);
        if ($exercises === []) {
            return [];
        }
        $now = time();
        // the same question the core block "To-Dos" asks
        $submit = array_map('intval', (new \ilExcAssMemberStateRepository())->getSubmitableAssignmentIdsOfUser($exercises, $userId));
        $set = $db->query('SELECT a.id, a.exc_id, a.title, a.type, a.time_stamp, t.ref_id, t.sub_id, t.own, t.created_by, s.ass_id book FROM exc_assignment a'
            . ' LEFT JOIN xsa_todo t ON t.ass_id = a.id LEFT JOIN xsa_cb_shared s ON s.ass_id = a.id'
            . ' WHERE ' . $db->in('a.exc_id', $exercises, false, 'integer')
            . ' AND (a.start_time IS NULL OR a.start_time < ' . $db->quote($now, 'integer') . ')'
            . ' AND (a.time_stamp IS NULL OR a.time_stamp = 0 OR a.time_stamp > ' . $db->quote($now - self::DAYS * 86400, 'integer')
            . ' OR ' . $db->in('a.id', $submit, false, 'integer') . ')');
        $rows = [];
        while ($row = $db->fetchAssoc($set)) {
            $rows[(int) $row['id']] ??= $row;
        }
        $submitted = self::submitted($db, array_keys($rows), [$userId]);
        $items = [];
        $places = [];
        foreach ($rows as $id => $row) {
            $due = ExerciseTask::due($row['time_stamp']);
            $todo = $row['own'] !== null;
            $ours = (int) ($row['own'] ?? 0) === 1 || $row['book'] !== null;
            $done = $submitted[$id][$userId] ?? null;
            if (!self::isShown($ours, in_array($id, $submit, true), $done, $due, $now)) {
                continue;
            }
            $exc = (int) $row['exc_id'];
            $places[$exc] ??= self::place($exc);
            [$ref, $group] = $places[$exc];
            if ($ref === 0) {
                continue;
            }
            $items[] = [
                'kind' => 'task',
                'id' => $id,
                'title' => (string) $row['title'],
                'due' => $due,
                'from' => $group,
                'by' => $row['book'] !== null ? 'book' : ($ours ? \ilObjUser::_lookupFullname((int) $row['created_by']) : ''),
                'ref' => $ours && $todo ? (int) $row['ref_id'] : 0,
                'sub' => $ours && $todo ? (int) $row['sub_id'] : 0,
                'exc' => $ref,
                'done' => $done !== null,
                'late' => $done === null && $due !== '' && $due < date('Y-m-d', $now),
                'tick' => $ours,
                'sheet' => false,
                'missing' => [],
            ];
        }
        return $items;
    }

    /** Given to this person alone. @return list<Item> */
    private static function personal(\ilDBInterface $db, int $userId): array
    {
        $items = [];
        $now = time();
        foreach ((new TodoRepository($db))->ofPerson($userId) as $todo) {
            if (self::isShown(true, false, $todo->done > 0 ? $todo->done : null, $todo->due, $now)) {
                $items[] = [
                    'kind' => 'person',
                    'id' => $todo->id,
                    'title' => $todo->title,
                    'due' => $todo->due,
                    'from' => '',
                    'by' => PersonTodos::name($todo->createdBy),
                    'ref' => $todo->refId,
                    'sub' => $todo->subId,
                    'exc' => 0,
                    'done' => $todo->done > 0,
                    'late' => $todo->done === 0 && $todo->due < date('Y-m-d', $now),
                    'tick' => true,
                    'sheet' => false,
                    'missing' => [],
                ];
            }
        }
        return $items;
    }

    /** @return array{0: int, 1: string} the exercise this person may open (0: none), and the group or course it lies in */
    private static function place(int $excId): array
    {
        global $DIC;
        foreach (\ilObject::_getAllReferences($excId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId) && $DIC->access()->checkAccess('read', '', (int) $refId)) {
                return [(int) $refId, \SchoolAdministration\Modules\ClassBook\Gui\Material::place((int) $refId)];
            }
        }
        return [0, ''];
    }

    /** @return list<Item> */
    private static function matters(\ilDBInterface $db, int $userId): array
    {
        return array_map(static fn(array $i): array => [
            'kind' => 'matter',
            'id' => $i['entry_id'],
            'title' => $i['title'],
            'due' => (string) $i['deadline'],
            'from' => \ilObjSchoolAdministration::lookupClassTitle($i['obj_id']),
            'by' => 'matter',
            'ref' => 0,
            'sub' => 0,
            'exc' => 0,
            'done' => false,
            'late' => $i['deadline'] !== null && $i['deadline'] < date('Y-m-d'),
            'tick' => false,
            'sheet' => $i['file_rid'] !== '',
            'missing' => $i['missing'],
        ], OpenItems::forUser($db, $userId));
    }

    /**
     * Who handed something in, alone or in a team, as ILIAS counts it.
     *
     * @param list<int> $assIds
     * @param list<int> $userIds
     * @return array<int, array<int, int>> assignment id => user id => time
     */
    public static function submitted(\ilDBInterface $db, array $assIds, array $userIds): array
    {
        if ($assIds === [] || $userIds === []) {
            return [];
        }
        $has = ' AND (r.filename IS NOT NULL OR r.atext IS NOT NULL) AND r.ts IS NOT NULL';
        $list = [];
        foreach ([
            'SELECT r.ass_id, r.user_id usr, r.ts FROM exc_returned r WHERE ' . $db->in('r.ass_id', $assIds, false, 'integer') . ' AND ' . $db->in('r.user_id', $userIds, false, 'integer') . $has,
            'SELECT r.ass_id, m.user_id usr, r.ts FROM exc_returned r JOIN il_exc_team m ON m.id = r.team_id AND m.ass_id = r.ass_id WHERE '
                . $db->in('r.ass_id', $assIds, false, 'integer') . ' AND ' . $db->in('m.user_id', $userIds, false, 'integer') . $has,
        ] as $query) {
            $set = $db->query($query);
            while ($row = $db->fetchAssoc($set)) {
                $time = (int) strtotime((string) $row['ts']);
                $list[(int) $row['ass_id']][(int) $row['usr']] = max($time, $list[(int) $row['ass_id']][(int) $row['usr']] ?? 0);
            }
        }
        return $list;
    }
}
