<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Modules\ClassBook\Gui\Material;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;

/**
 * To-dos from teachers for ILIAS groups and courses (user message 2026-12-29, "es sollte
 * einen eigenen to button geben. für lehrer das sie todos geben und für
 * schüler dass sie todos sehen"). ILIAS fills its block "To-Dos" only from
 * exercises, so a to-do becomes an assignment of the exercise "To-dos" in the
 * group; an assignment of an existing exercise is taken as it
 * is, never made twice.
 */
final class TodoService
{
    private readonly TodoRepository $repo;

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
        $this->repo = new TodoRepository($db);
    }

    // ---------------------------------------------------------------------
    // Giving
    // ---------------------------------------------------------------------

    /** Only after TodoGroups::mayGive(): a teacher needs no right of ILIAS for it (user message 2026-12-29). */
    public function give(int $group, string $title, string $due, int $refId, int $subId, int $userId, bool $remind = false): void
    {
        $exercise = $this->exercise($group);
        $title = Todo::clean($title);
        $assId = GroupExercise::add($exercise, $title, $this->html($title, $refId, $subId, $userId), Todo::deadline($due));
        $this->repo->save(new Todo(0, $group, $title, $due, $refId, $subId, $refId > 0 ? Material::currentTitle($refId, $subId) : '', $assId, true, $userId, remind: $remind));
    }

    /**
     * An assignment somebody made in an exercise: the group becomes
     * participant, else "To-Dos" does not show it. Only in the same group
     * and only by who may change the exercise.
     *
     * @param array{ref: int, ass: int, title: string, due: string} $task from ExerciseTask::open()
     * @return ?string null: given; else the language variable of the reason
     */
    public function giveExercise(int $group, array $task, int $userId, bool $remind = false): ?string
    {
        global $DIC;
        foreach ($this->repo->ofGroups([$group]) as $todo) {
            if ($todo->assId === $task['ass']) {
                return 'todo_exc_twice';
            }
        }
        $exercise = new \ilObjExercise($task['ref']);
        if ($exercise->getOfflineStatus()) {
            return 'todo_exc_offline';
        }
        if (!$DIC->repositoryTree()->isGrandChild($group, $task['ref'])) {
            return 'todo_exc_elsewhere';
        }
        if (array_diff(GroupExercise::students($group), array_map('intval', \ilExerciseMembers::_getMembers($exercise->getId()))) !== []) {
            if (!$DIC->access()->checkAccess('write', '', $task['ref'])) {
                return 'todo_exc_no_right';
            }
            GroupExercise::members($exercise, $group);
        }
        $this->repo->save(new Todo(0, $group, Todo::clean($task['title']), $task['due'], $task['ref'], 0, $exercise->getTitle(), $task['ass'], false, $userId, remind: $remind));
        return null;
    }

    /** The first few of the class stand for all: rights in ILIAS go by roles. */
    public function canOpen(int $group, int $refId): bool
    {
        global $DIC;
        $some = array_slice(GroupExercise::students($group), 0, 3);
        foreach ($some as $usrId) {
            if ($DIC->access()->checkAccessOfUser($usrId, 'read', '', $refId)) {
                return true;
            }
        }
        return $some === [];
    }

    private function html(string $title, int $refId, int $subId, int $userId): string
    {
        $link = $refId > 0 ? (new Material($this->plugin))->link(['ref' => $refId, 'sub' => $subId, 'title' => '']) : '';
        return Todo::html($title, $this->plugin->txt('todo_open_label'), $link, sprintf($this->plugin->txt('todo_from'), \ilObjUser::_lookupFullname($userId)));
    }

    /** The exercise "To-dos" of the group, made with the first to-do. */
    private function exercise(int $group): \ilObjExercise
    {
        $refId = $this->repo->exercises()[$group] ?? 0;
        if (GroupExercise::alive($refId)) {
            $exercise = new \ilObjExercise($refId);
        } else {
            $exercise = GroupExercise::create($this->plugin->txt('todo_mainbar'), $group);
            $this->repo->saveExercise($group, $exercise->getRefId());
        }
        GroupExercise::members($exercise, $group);
        return $exercise;
    }

    // ---------------------------------------------------------------------
    // Changing and taking back
    // ---------------------------------------------------------------------

    /** Only a to-do with an assignment of its own. What the students ticked stays. */
    public function change(Todo $todo, string $title, string $due, int $refId, int $subId, bool $remind): bool
    {
        if ($todo->usrId > 0) {
            (new PersonTodos($this->db, $this->plugin))->change($todo, $title, $due, $refId, $subId, $remind);
            return true;
        }
        if (!$todo->own || !isset($this->tasks([$todo])[$todo->assId])) {
            return false;
        }
        $title = Todo::clean($title);
        $task = new \ilExAssignment($todo->assId);
        $task->setTitle($title);
        $task->setInstruction($this->html($title, $refId, $subId, $todo->createdBy));
        $task->setDeadline(Todo::deadline($due));
        $task->update();
        $this->repo->save(new Todo($todo->id, $todo->group, $title, $due, $refId, $subId, $refId > 0 ? Material::currentTitle($refId, $subId) : '', $todo->assId, true, $todo->createdBy, remind: $remind));
        return true;
    }

    /** The own assignment goes with the ticks; one of an existing exercise stays in ILIAS. */
    public function delete(Todo $todo): void
    {
        if ($todo->usrId > 0) {
            (new PersonTodos($this->db, $this->plugin))->delete($todo);
            return;
        }
        $row = $this->tasks([$todo])[$todo->assId] ?? null;
        if ($todo->own && $row !== null) {
            (new \ilExAssignment($todo->assId))->delete(new \ilObjExercise($row['exc'], false));
        }
        $this->repo->delete($todo->id);
    }

    /**
     * Title and date as they are in ILIAS now.
     *
     * @param list<Todo> $todos
     * @return array<int, array{exc: int, title: string, due: string}> assignment id => …; one that is missing was deleted in ILIAS
     */
    public function tasks(array $todos): array
    {
        $ids = array_values(array_filter(array_map(static fn(Todo $t): int => $t->assId, $todos)));
        if ($ids === []) {
            return [];
        }
        $set = $this->db->query('SELECT id, exc_id, title, time_stamp FROM exc_assignment WHERE ' . $this->db->in('id', $ids, false, 'integer'));
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            if (\ilObject::_hasUntrashedReference((int) $row['exc_id'])) {
                $list[(int) $row['id']] = ['exc' => (int) $row['exc_id'], 'title' => (string) $row['title'], 'due' => ExerciseTask::due($row['time_stamp'])];
            }
        }
        return $list;
    }

    /** @return array{done: int, open: list<string>} number of students of the class who are done, names of the others */
    public function state(int $assId, int $group): array
    {
        $students = GroupExercise::students($group);
        $done = array_keys(OwnTodos::submitted($this->db, [$assId], $students)[$assId] ?? []);
        $open = array_map(static function (int $id): string {
            $name = \ilObjUser::_lookupName($id);
            return $name['lastname'] . ', ' . $name['firstname'];
        }, array_values(array_diff($students, $done)));
        sort($open, SORT_LOCALE_STRING);
        return ['done' => count($students) - count($open), 'open' => $open];
    }

    /** People who joined a group later get its to-dos (hourly cron job). @return int number of people added */
    public function updateMembers(): int
    {
        $added = 0;
        foreach ($this->repo->exercises() as $group => $refId) {
            // deleted for good, no longer in the trash either
            if (!\ilObject::_exists($group, true)) {
                $this->repo->deleteGroup($group);
                continue;
            }
            $added += $this->update($group, $refId);
        }
        (new PersonTodos($this->db, $this->plugin))->tidyUp();
        // and the exercises somebody else made, as long as the to-do runs
        foreach ($this->repo->ofOtherExercises() as $todo) {
            if ($todo->due === '' || $todo->due >= date('Y-m-d')) {
                $added += $this->update($todo->group, $todo->refId);
            }
        }
        return $added;
    }

    private function update(int $group, int $refId): int
    {
        if (!GroupStaff::isGroup($group) || !GroupExercise::alive($refId)) {
            return 0;
        }
        try {
            return GroupExercise::members(new \ilObjExercise($refId), $group);
        } catch (\Throwable) {
            // one group with a problem never stops the others
            return 0;
        }
    }
}
