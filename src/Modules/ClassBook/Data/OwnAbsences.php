<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;

/**
 * What the class books say about the person logged in: only through a
 * CONFIRMED link of the account to an active student, only hours closed,
 * never a remark. A class book is shown until two months after its last
 * period.
 *
 * @phpstan-type Own list<array{day: string, block: string, mark: string, minutes: int, excuse: string, subject: string}>
 */
final class OwnAbsences
{
    private const SHOWN_AFTER_END = 60;

    /** @return list<array{obj_id: int, marks: Own}> one per class book with closed hours of this student */
    public static function forUser(\ilDBInterface $db, int $userId): array
    {
        if ($userId <= 0 || $userId === ANONYMOUS_USER_ID || !ModuleRegistry::isEnabled(ClassBookModule::ID) || !(new ClassBookSettings())->showOwn()) {
            return [];
        }
        $set = $db->queryF(
            'SELECT e.id entry_id, e.obj_id, l.student_id FROM xsa_acc_link l'
            . ' JOIN xsa_school_student st ON st.id = l.student_id AND st.archived = 0'
            . ' JOIN xsa_entry e ON e.obj_id = l.obj_id AND e.module = %s'
            . ' WHERE l.usr_id = %s AND l.state = %s ORDER BY e.id DESC',
            ['text', 'integer', 'text'],
            [ClassBookModule::ID, $userId, 'confirmed']
        );
        $repo = new BookRepository($db);
        $until = Plan::add(date('Y-m-d'), -self::SHOWN_AFTER_END);
        $books = [];
        while ($row = $db->fetchAssoc($set)) {
            $entryId = (int) $row['entry_id'];
            $objId = (int) $row['obj_id'];
            $last = $repo->plan($entryId)->last();
            if ($last === null || $last < $until || Demo::isDemo($objId) || !\ilObject::_hasUntrashedReference($objId)) {
                continue;
            }
            $marks = Statistics::ofStudents($repo->marks($entryId, '0000-00-00', '9999-12-31'), $repo->closed($entryId, '0000-00-00', '9999-12-31'))[(int) $row['student_id']] ?? [];
            if ($marks !== []) {
                $books[] = ['obj_id' => $objId, 'marks' => $marks];
            }
        }
        return $books;
    }

    /**
     * The days missed or late, newest first.
     *
     * @param Own $marks
     * @return array<string, array{whole: bool, missed: list<string>, late: array<string, int>, states: list<string>}>
     *   "missed": blocks, "late": block => minutes, "states": F, E, A, U without doubles;
     *   a late arrival has one only once it was excused or not
     */
    public static function days(array $marks): array
    {
        $entered = [];
        $days = [];
        usort($marks, static fn(array $a, array $b): int => [$b['day'], (int) $a['block']] <=> [$a['day'], (int) $b['block']]);
        foreach ($marks as $m) {
            $day = $m['day'];
            $entered[$day] = ($entered[$day] ?? 0) + (Marks::counts($m['mark']) ? 1 : 0);
            $absent = Marks::isAbsent($m['mark']);
            if (!$absent && $m['mark'] !== Marks::LATE) {
                continue;
            }
            $days[$day] ??= ['whole' => false, 'missed' => [], 'late' => [], 'states' => []];
            if ($absent) {
                $days[$day]['missed'][] = $m['block'];
            } else {
                $days[$day]['late'][$m['block']] = $m['minutes'];
            }
            $state = $absent ? $m['mark'] : $m['excuse'];
            if ($state !== '' && !in_array($state, $days[$day]['states'], true)) {
                $days[$day]['states'][] = $state;
            }
        }
        foreach ($days as $day => $d) {
            $days[$day]['whole'] = count($d['missed']) === $entered[$day];
        }
        return $days;
    }
}
