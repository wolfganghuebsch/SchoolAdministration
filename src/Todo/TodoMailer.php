<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Calendar\CalendarSync;
use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\PollTexts;

/**
 * Mails about to-dos (user decision 2026-12-29, "Ja, beides, je To-do
 * abschaltbar"): one when it is given, one the day before to who is not done.
 * From the account of the teacher; several people in Bcc, so nobody sees
 * the others. Texts are text blocks in Administration › General › Mailtexte.
 */
final class TodoMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /** @param list<int> $userIds */
    public function announce(int $senderId, array $userIds, string $title, string $due): bool
    {
        return $this->send('mail_todo', $senderId, array_values(array_diff($userIds, [$senderId])), $title, $due);
    }

    /** Daily cron job. @return int number of to-dos a mail went out for */
    public function remind(string $today): int
    {
        $repo = new TodoRepository($this->db);
        $sent = 0;
        foreach ($repo->withReminder($today) as ['todo' => $todo, 'created' => $created]) {
            try {
                if ($this->remindOne($todo, $created, $today)) {
                    $repo->setReminded($todo->id);
                    $sent++;
                }
            } catch (\Throwable $e) {
                // one with a problem never stops the others
                \ilLoggerFactory::getRootLogger()->error('xsa_todos: ' . $e->getMessage());
            }
        }
        return $sent;
    }

    private function remindOne(Todo $todo, int $created, string $today): bool
    {
        if ($todo->usrId > 0) {
            return Todo::reminderDue($todo->due, $created, $today) && $this->send('mail_todo_remind', $todo->createdBy, [$todo->usrId], $todo->title, $todo->due);
        }
        $objId = GroupStaff::isGroup($todo->group) ? (new GroupLink($this->db))->objectOf($todo->group) : 0;
        // as it is in ILIAS now: deleted there, or the date moved
        $task = (new TodoService($this->db, $this->plugin))->tasks([$todo])[$todo->assId] ?? null;
        if (!GroupStaff::isGroup($todo->group) || $objId > 0 && Demo::isDemo($objId) || $task === null || !Todo::reminderDue($task['due'], $created, $today)) {
            return false;
        }
        $students = GroupExercise::students($todo->group);
        $open = array_values(array_diff($students, array_keys(OwnTodos::submitted($this->db, [$todo->assId], $students)[$todo->assId] ?? [])));
        return $this->send('mail_todo_remind', $todo->createdBy, $open, $task['title'], $task['due']);
    }

    /** @param list<int> $userIds */
    private function send(string $kind, int $senderId, array $userIds, string $title, string $due): bool
    {
        $sender = (string) \ilObjUser::_lookupLogin($senderId);
        $logins = array_values(array_unique(array_filter(array_map(static fn(int $id): string => (string) \ilObjUser::_lookupLogin($id), $userIds))));
        if ($sender === '' || $logins === []) {
            return false;
        }
        $texts = new PollTexts($this->db, $this->plugin);
        $values = [
            'Titel' => $title,
            'Datum' => $due !== '' ? date('d.m.Y', (int) strtotime($due)) : '–',
            'Link' => CalendarSync::todosLink(),
            'Absender' => PersonTodos::name($senderId),
        ];
        // ILIAS needs a recipient in "To": the sender (a copy for the inbox), everybody else in Bcc
        $one = count($logins) === 1;
        return (new \ilMail($senderId))->enqueue(
            $one ? $logins[0] : $sender,
            '',
            $one ? '' : implode(',', $logins),
            TextBlocks::fill($texts->get($kind . '_subject'), $values),
            TextBlocks::fill($texts->get($kind . '_body'), $values),
            []
        ) === [];
    }
}
