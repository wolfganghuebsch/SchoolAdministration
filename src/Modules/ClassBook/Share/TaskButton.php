<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Share;

use SchoolAdministration\Todo\TodoRepository;

/**
 * "Erledigt" on the ILIAS page of a task from the class book or a to-do. ILIAS takes a
 * task out of "To-Dos" once something was handed in, so the button hands in
 * the word "Erledigt". Only for the person logged in, only for text
 * assignments (a file cannot be ticked off), only until the deadline.
 */
final class TaskButton
{
    /** Called by the plugin SchoolAdministrationTab before the tabs of a page are drawn. */
    public static function add(): void
    {
        global $DIC;
        $path = array_map('strtolower', array_map('strval', $DIC->ctrl()->getCurrentClassPath()));
        $query = $DIC->http()->wrapper()->query();
        if (end($path) !== 'ilassignmentpresentationgui' || !$query->has('ass_id') || !$query->has('ref_id')) {
            return;
        }
        $toInt = $DIC->refinery()->kindlyTo()->int();
        $id = $query->retrieve('ass_id', $toInt);
        $submission = self::submission($id);
        if ($submission === null) {
            return;
        }
        /** @var \ilPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $gui = \ilSchoolAdministrationTaskGUI::class;
        $DIC->ctrl()->setParameterByClass($gui, 'ass_id', $id);
        $DIC->ctrl()->setParameterByClass($gui, 'ref_id', $query->retrieve('ref_id', $toInt));
        $done = $submission->hasSubmitted();
        $link = $DIC->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, $gui], $done ? 'undo' : 'done');
        $DIC->ctrl()->clearParametersByClass($gui);
        $button = $DIC->ui()->factory()->button();
        $DIC->toolbar()->addComponent($done ? $button->standard($plugin->txt('cb_task_undo'), $link) : $button->primary($plugin->txt('cb_task_done'), $link));
    }

    /**
     * The own submission of a task of a class book or a to-do that can still be ticked off, else null.
     *
     * @param bool $late also after the deadline (list "To-dos"): done, but forgotten to tick
     */
    public static function submission(int $assignmentId, bool $late = false): ?\ilExSubmission
    {
        global $DIC;
        $userId = (int) $DIC->user()->getId();
        if ($assignmentId <= 0 || !(new ShareRepository($DIC->database()))->isTask($assignmentId) && !(new TodoRepository($DIC->database()))->isOwnTask($assignmentId)) {
            return null;
        }
        $task = new \ilExAssignment($assignmentId);
        if ($task->getType() !== \ilExAssignment::TYPE_TEXT || !in_array($userId, array_map('intval', \ilExerciseMembers::_getMembers($task->getExerciseId())), true)) {
            return null;
        }
        $submission = new \ilExSubmission($task, $userId);
        return $late || $submission->canSubmit() ? $submission : null;
    }
}
