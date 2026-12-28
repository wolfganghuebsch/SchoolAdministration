<?php

declare(strict_types=1);

use SchoolAdministration\Modules\ClassBook\Share\TaskButton;

/**
 * "Erledigt" and "Doch nicht erledigt" on the ILIAS page of a task from the
 * class book: hands in the word for the person logged in, or takes it back,
 * and returns to the task.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationTaskGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationTaskGUI implements ilCtrlSecurityInterface
{
    /** Both change something: ILIAS then only takes links with its token. */
    public function getUnsafeGetCommands(): array
    {
        return ['done', 'undo'];
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    public function executeCommand(): void
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $number = static fn(string $name): int => $query->has($name) ? $query->retrieve($name, $DIC->refinery()->byTrying([$DIC->refinery()->kindlyTo()->int(), $DIC->refinery()->always(0)])) : 0;
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $refId = $number('ref_id');
        $command = (string) $DIC->ctrl()->getCmd();
        $submission = $DIC->access()->checkAccess('read', '', $refId) ? TaskButton::submission($number('ass_id')) : null;
        $tpl = $DIC->ui()->mainTemplate();
        if ($submission === null || ilObject::_lookupObjId($refId) !== $submission->getAssignment()->getExerciseId()) {
            $tpl->setOnScreenMessage('failure', $plugin->txt('cb_task_closed'), true);
            $DIC->ctrl()->redirectToURL('ilias.php?baseClass=ilDashboardGUI');
        }
        if ($command === 'done' && !$submission->hasSubmitted()) {
            $submission->updateTextSubmission($plugin->txt('cb_task_done'));
            $tpl->setOnScreenMessage('success', $plugin->txt('cb_task_done_message'), true);
        } elseif ($command === 'undo') {
            $submission->updateTextSubmission('');
            $tpl->setOnScreenMessage('success', $plugin->txt('cb_task_undo_message'), true);
        }
        $DIC->ctrl()->redirectToURL($DIC->exercise()->internal()->gui()->permanentLink()->getPermanentLink($refId, $submission->getAssignment()->getId()));
    }
}
