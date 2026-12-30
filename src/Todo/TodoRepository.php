<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

/**
 * The to-dos teachers have given (xsa_todo) and per group or course the ILIAS exercise
 * that holds them (xsa_todo_exc). Who of a group has done what is only in ILIAS;
 * a to-do for one person is only here.
 */
final class TodoRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @param list<int> $groups @return list<Todo> the next date first, those without one last */
    public function ofGroups(array $groups): array
    {
        return $groups === [] ? [] : $this->where($this->db->in('grp_ref_id', $groups, false, 'integer'));
    }

    /** @return list<Todo> */
    public function byGiver(int $userId): array
    {
        return $this->where('created_by = ' . $this->db->quote($userId, 'integer'));
    }

    /** @return list<Todo> given to this person alone */
    public function ofPerson(int $userId): array
    {
        return $userId > 0 ? $this->where('usr_id = ' . $this->db->quote($userId, 'integer')) : [];
    }

    /** @return list<Todo> all for single persons */
    public function ofPersons(): array
    {
        return $this->where('usr_id > 0');
    }

    /** @return list<array{todo: Todo, created: int}> with a reminder that has not gone out; the date of an existing exercise may have moved */
    public function withReminder(string $today): array
    {
        $set = $this->db->query('SELECT * FROM xsa_todo WHERE remind = 1 AND reminded = 0 AND done = 0 AND (own = 0 OR due >= ' . $this->db->quote($today, 'text') . ')');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['todo' => self::fromRow($row), 'created' => (int) $row['created']];
        }
        return $list;
    }

    public function setReminded(int $id): void
    {
        $this->db->update('xsa_todo', ['reminded' => ['integer', time()]], ['id' => ['integer', $id]]);
    }

    /** Only by the person it is for. */
    public function setDone(int $id, int $userId, bool $done): void
    {
        $this->db->update('xsa_todo', ['done' => ['integer', $done ? time() : 0]], ['id' => ['integer', $id], 'usr_id' => ['integer', $userId]]);
    }

    /** @return list<Todo> with an assignment of an exercise somebody else made */
    public function ofOtherExercises(): array
    {
        return $this->where('own = 0');
    }

    /** @return list<Todo> */
    private function where(string $condition): array
    {
        $set = $this->db->query('SELECT * FROM xsa_todo WHERE ' . $condition . ' ORDER BY id');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = self::fromRow($row);
        }
        usort($list, static fn(Todo $a, Todo $b): int => [$a->due === '', $a->due, $a->id] <=> [$b->due === '', $b->due, $b->id]);
        return $list;
    }

    public function get(int $id): ?Todo
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT * FROM xsa_todo WHERE id = %s', ['integer'], [$id]));
        return $row ? self::fromRow($row) : null;
    }

    private static function fromRow(array $row): Todo
    {
        return new Todo(
            (int) $row['id'],
            (int) $row['grp_ref_id'],
            (string) ($row['title'] ?? ''),
            (string) ($row['due'] ?? ''),
            (int) $row['ref_id'],
            (int) $row['sub_id'],
            (string) ($row['ref_title'] ?? ''),
            (int) $row['ass_id'],
            (int) $row['own'] === 1,
            (int) $row['created_by'],
            (int) $row['usr_id'],
            (int) $row['done'],
            (int) $row['remind'] === 1
        );
    }

    /** New with id 0. @return int its id */
    public function save(Todo $todo): int
    {
        $values = [
            'title' => ['text', $todo->title],
            'due' => ['text', $todo->due],
            'ref_id' => ['integer', $todo->refId],
            'sub_id' => ['integer', $todo->subId],
            'ref_title' => ['text', mb_substr($todo->refTitle, 0, 255)],
            'ass_id' => ['integer', $todo->assId],
            'own' => ['integer', (int) $todo->own],
            'remind' => ['integer', (int) $todo->remind],
        ];
        if ($todo->id > 0) {
            // another date: the reminder goes out again
            if ($this->get($todo->id)?->due !== $todo->due) {
                $values['reminded'] = ['integer', 0];
            }
            $this->db->update('xsa_todo', $values, ['id' => ['integer', $todo->id]]);
            return $todo->id;
        }
        $id = (int) $this->db->nextId('xsa_todo');
        $this->db->insert('xsa_todo', $values + [
            'id' => ['integer', $id],
            'grp_ref_id' => ['integer', $todo->group],
            'usr_id' => ['integer', $todo->usrId],
            'created' => ['integer', time()],
            'created_by' => ['integer', $todo->createdBy],
        ]);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_todo WHERE id = %s', ['integer'], [$id]);
    }

    /** The group is gone for good, and its exercise with it. */
    public function deleteGroup(int $group): void
    {
        $this->db->manipulateF('DELETE FROM xsa_todo WHERE grp_ref_id = %s', ['integer'], [$group]);
        $this->db->manipulateF('DELETE FROM xsa_todo_exc WHERE grp_ref_id = %s', ['integer'], [$group]);
    }

    /** An assignment the plugin made for a to-do. */
    public function isOwnTask(int $assignmentId): bool
    {
        return $this->db->fetchAssoc($this->db->queryF('SELECT id FROM xsa_todo WHERE ass_id = %s AND own = 1', ['integer'], [$assignmentId])) !== null;
    }

    /** @return array<int, int> ref id of the group => ref id of its exercise */
    public function exercises(): array
    {
        $set = $this->db->query('SELECT grp_ref_id, exc_ref FROM xsa_todo_exc');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['grp_ref_id']] = (int) $row['exc_ref'];
        }
        return $list;
    }

    public function saveExercise(int $group, int $refId): void
    {
        $this->db->replace('xsa_todo_exc', ['grp_ref_id' => ['integer', $group]], ['exc_ref' => ['integer', $refId]]);
    }
}
