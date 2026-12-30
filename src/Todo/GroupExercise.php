<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Modules\ClassBook\Share\ShareRepository;

/**
 * An ILIAS exercise the plugin makes in a group or course, so that tasks
 * stand in the core block "To-Dos". Used by the class book and by "To-dos".
 * Exercise and assignments are ordinary ILIAS data and stay when the plugin
 * is gone.
 */
final class GroupExercise
{
    public static function alive(int $refId): bool
    {
        return $refId > 0 && \ilObject::_lookupType($refId, true) === 'exc' && !\ilObject::_isInTrash($refId);
    }

    /** @return list<int> ref ids of all exercises the plugin made: never offered as something to choose */
    public static function made(\ilDBInterface $db): array
    {
        return array_values(array_unique([
            ...array_column((new ShareRepository($db))->exercises(), 'exercise'),
            ...array_values((new TodoRepository($db))->exercises()),
        ]));
    }

    public static function mayCreate(int $group): bool
    {
        global $DIC;
        return $DIC->rbac()->system()->checkAccess('create', $group, 'exc');
    }

    /** The caller decides who may: the class book asks mayCreate(), a to-do needs no right (user message 2026-12-29). */
    public static function create(string $title, int $group): \ilObjExercise
    {
        $exercise = new \ilObjExercise();
        $exercise->setTitle($title);
        $exercise->create();
        $exercise->createReference();
        $exercise->putInTree($group);
        $exercise->setPermissions($group);
        $exercise->saveData();
        $exercise->getObjectProperties()->storePropertyIsOnline(new \ilObjectPropertyIsOnline(true));
        return $exercise;
    }

    /** @return list<int> everybody of the group who is no teacher */
    public static function students(int $group): array
    {
        return array_values(array_diff(
            array_map('intval', \ilParticipants::getInstance($group)->getMembers()),
            array_keys(GroupStaff::of($group))
        ));
    }

    /** "To-Dos" only shows tasks to participants of the exercise. @return int number added */
    public static function members(\ilObjExercise $exercise, int $group): int
    {
        $missing = array_diff(self::students($group), array_map('intval', \ilExerciseMembers::_getMembers($exercise->getId())));
        if ($missing !== []) {
            (new \ilExerciseMembers($exercise))->assignMembers(array_values($missing));
        }
        return count($missing);
    }

    /** @return int id of the new assignment */
    public static function add(\ilObjExercise $exercise, string $title, string $html, ?int $deadline): int
    {
        $task = new \ilExAssignment();
        $task->setExerciseId($exercise->getId());
        $task->setType(\ilExAssignment::TYPE_TEXT);
        $task->setMandatory(false);
        $task->setDeadlineMode(\ilExAssignment::DEADLINE_ABSOLUTE);
        // without these three save() fails, they only matter for peer feedback
        $task->setPeerReviewValid(1);
        $task->setPeerReviewChars(null);
        $task->setPeerReviewCriteriaCatalogue(null);
        $task->setTitle($title);
        $task->setInstruction($html);
        $task->setDeadline($deadline);
        $task->save();
        return $task->getId();
    }
}
