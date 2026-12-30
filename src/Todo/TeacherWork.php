<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\School\Gui\EventsTab;
use SchoolAdministration\School\OpenWork;
use SchoolAdministration\School\Staff;

/**
 * What a teacher has to do (user message 2026-12-29, "was ich machen muss"):
 * the own ILIAS exercises as for everybody (OwnTodos), and "Jetzt zu tun" of
 * all own classes (OpenWork), in one list. Never for demo objects.
 *
 * @phpstan-import-type Step from OpenWork
 */
final class TeacherWork
{
    private const SESSION = 'xsa_todo_count';
    /** The number in the main bar is asked again after so many seconds, or after a change in a class. */
    private const KEEP = 300;

    /** @return list<array<string, mixed>> OwnTodos and rows of the classes (kind "work"), open first, by date */
    public static function forUser(\ilDBInterface $db, \ilPlugin $plugin, int $userId): array
    {
        $items = OwnTodos::forUser($db, $userId);
        $today = date('Y-m-d');
        foreach (self::classes($db, $userId) as $objId => $refId) {
            $class = \ilObjSchoolAdministration::lookupClassTitle($objId);
            foreach ((new OpenWork($db, $plugin, $objId, $refId, $userId))->steps() as $step) {
                $items[] = [
                    'kind' => 'work',
                    'title' => $step['title'],
                    'due' => $step['date'],
                    'from' => $class,
                    'done' => false,
                    'late' => $step['until'] && $step['date'] !== '' && $step['date'] < $today,
                    'step' => $step,
                    'ref' => $refId,
                ];
            }
        }
        $items = OwnTodos::sort($items);
        \ilSession::set(self::SESSION, [time(), self::count($items)]);
        return $items;
    }

    /** For the main bar, on every page: cheap. */
    public static function countOpen(\ilDBInterface $db, \ilPlugin $plugin, int $userId): int
    {
        $kept = \ilSession::get(self::SESSION);
        if (is_array($kept) && self::isFresh((int) ($kept[0] ?? 0), time())) {
            return (int) ($kept[1] ?? 0);
        }
        // also after an error it is not tried again on every page
        \ilSession::set(self::SESSION, [time(), 0]);
        return self::count(self::forUser($db, $plugin, $userId));
    }

    public static function isFresh(int $time, int $now): bool
    {
        return $time > $now - self::KEEP && $time <= $now;
    }

    /** Something changed in a class: the number is counted anew on the next page. */
    public static function forget(): void
    {
        \ilSession::clear(self::SESSION);
    }

    /** @param list<array<string, mixed>> $items */
    private static function count(array $items): int
    {
        return count(array_filter($items, static fn(array $i): bool => !$i['done']));
    }

    /** @return array<int, int> own classes, with a group or only in the repository: obj id => ref id */
    private static function classes(\ilDBInterface $db, int $userId): array
    {
        $links = new GroupLink($db);
        $ids = array_map($links->objectOf(...), (new TodoGroups($db, $userId))->own());
        $user = $db->quote($userId, 'integer');
        $set = $db->query('SELECT obj_id FROM xsa_teacher WHERE usr_id = ' . $user . " UNION SELECT obj_id FROM object_data WHERE type = 'xsa' AND owner = " . $user);
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            // having made it counts only while nobody is in the Kollegium
            if (!Staff::isSetUp($objId) || Staff::isTeacher($objId, $userId)) {
                $ids[] = $objId;
            }
        }
        $list = [];
        foreach (array_unique($ids) as $objId) {
            $refId = $objId > 0 && !Demo::isDemo($objId) ? GroupLink::aliveRef($objId) : 0;
            if ($refId > 0 && EventsTab::mayEnter($refId, $objId, $userId)) {
                $list[$objId] = $refId;
            }
        }
        return $list;
    }
}
