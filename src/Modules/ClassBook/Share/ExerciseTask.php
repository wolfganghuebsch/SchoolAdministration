<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Share;

use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;

/**
 * Assignments teachers have made in ILIAS exercises themselves (user messages
 * 2026-12-27, "die sache steht im konflikt mit dem aufgaben modul", "das
 * übung heißt"): the class book points to one instead of making a second
 * one, so a task stands only once in "To-Dos". Title and deadline are always
 * those of the exercise.
 */
final class ExerciseTask
{
    /**
     * Assignments of these exercises that are open on a day, for a person who may read them.
     *
     * @param list<int> $refIds
     * @return array<string, array{ref: int, ass: int, title: string, due: string, exercise: string, offline: bool}> "ref_ass" => assignment
     */
    public static function open(array $refIds, string $day): array
    {
        global $DIC;
        $list = [];
        foreach ($refIds as $refId) {
            if (\ilObject::_lookupType($refId, true) !== 'exc' || \ilObject::_isInTrash($refId) || !$DIC->access()->checkAccess('read', '', $refId)) {
                continue;
            }
            $objId = \ilObject::_lookupObjId($refId);
            $offline = \ilObject::lookupOfflineStatus($objId) === true;
            $exercise = \ilObject::_lookupTitle($objId);
            $set = $DIC->database()->queryF('SELECT id, title, time_stamp FROM exc_assignment WHERE exc_id = %s ORDER BY order_nr', ['integer'], [$objId]);
            while ($row = $DIC->database()->fetchAssoc($set)) {
                $due = self::due($row['time_stamp']);
                if ($due === '' || $due >= $day) {
                    $list[$refId . '_' . $row['id']] = ['ref' => $refId, 'ass' => (int) $row['id'], 'title' => (string) $row['title'], 'due' => $due, 'exercise' => $exercise, 'offline' => $offline];
                }
            }
        }
        // the next deadline first, those without one last; the order of ILIAS else
        uasort($list, static fn(array $a, array $b): int => [$a['due'] === '', $a['due']] <=> [$b['due'] === '', $b['due']]);
        return $list;
    }

    /** Day of a deadline of ILIAS, '' for none. */
    public static function due(mixed $timestamp): string
    {
        return (int) $timestamp > 0 ? date('Y-m-d', (int) $timestamp) : '';
    }

    /** @return list<int> exercises of the group or course of a class, without those the class books made themselves */
    public static function ofClass(int $objId): array
    {
        global $DIC;
        $group = (new GroupLink($DIC->database()))->groupOf($objId);
        if (!GroupStaff::isGroup($group)) {
            return [];
        }
        $tree = $DIC->repositoryTree();
        $refs = array_map('intval', $tree->getSubTree($tree->getNodeData($group), false, ['exc']));
        return array_values(array_diff($refs, array_column((new ShareRepository($DIC->database()))->exercises(), 'exercise')));
    }

    /** Escaped link to the page of the assignment, only the title if it is gone. @param array{task: string, ass: int, exc: int} $lesson */
    public static function link(array $lesson, \ilPlugin $plugin): string
    {
        global $DIC;
        $title = str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($lesson['task'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        if (!self::alive($lesson['exc'], $lesson['ass'])) {
            return '<span class="xsa-cb-gone">' . $title . ' (' . $plugin->txt('cb_material_gone') . ')</span>';
        }
        $url = $DIC->exercise()->internal()->gui()->permanentLink()->getPermanentLink($lesson['exc'], $lesson['ass']);
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '" target="_blank" rel="noopener">' . $title . '</a>';
    }

    public static function alive(int $refId, int $assignmentId): bool
    {
        global $DIC;
        return $refId > 0 && \ilObject::_lookupType($refId, true) === 'exc' && !\ilObject::_isInTrash($refId)
            && $DIC->database()->fetchAssoc($DIC->database()->queryF('SELECT id FROM exc_assignment WHERE id = %s', ['integer'], [$assignmentId])) !== null;
    }
}
