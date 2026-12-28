<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Polls of a School Administration object and the answers of the teachers
 * (xsa_poll, xsa_poll_answer). Deleted with the object, by hand or after
 * the period given in the poll (daily cron job).
 */
final class PollRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<Poll> newest deadline first */
    public function byObject(int $objId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_poll WHERE obj_id = %s ORDER BY deadline DESC, id DESC', ['integer'], [$objId]);
        $polls = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $polls[] = self::toPoll($row);
        }
        return $polls;
    }

    public function get(int $id, int $objId): ?Poll
    {
        $set = $this->db->queryF('SELECT * FROM xsa_poll WHERE id = %s AND obj_id = %s', ['integer', 'integer'], [$id, $objId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? self::toPoll($row) : null;
    }

    /** @return list<Poll> all polls (cron job) */
    public function all(): array
    {
        $set = $this->db->query('SELECT * FROM xsa_poll');
        $polls = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $polls[] = self::toPoll($row);
        }
        return $polls;
    }

    /**
     * @param list<array{id: int, title: string}> $options
     * @return int id
     */
    /** @param list<int> $voters who is asked */
    public function save(?Poll $old, int $objId, string $question, array $options, bool $multi, string $deadline, int $remindDays, ?int $deleteDays, int $userId, array $voters): int
    {
        $values = [
            'question' => ['text', mb_substr($question, 0, 1000)],
            'options' => ['clob', json_encode($options, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            'multi' => ['integer', $multi ? 1 : 0],
            'deadline' => ['date', $deadline],
            'remind_days' => ['integer', max(0, $remindDays)],
            'delete_days' => ['integer', $deleteDays],
            'voters' => ['clob', json_encode(array_values(array_map('intval', $voters)), JSON_THROW_ON_ERROR)],
        ];
        if ($old !== null) {
            // a later deadline or another reminder day: the automatic reminder may come again
            if ($old->deadline !== $deadline || $old->remindDays !== $remindDays) {
                $values['reminded'] = ['integer', 0];
            }
            $this->db->update('xsa_poll', $values, ['id' => ['integer', $old->id]]);
            // answers that are gone lose their votes
            $ids = array_map(static fn(array $o): int => $o['id'], $options);
            foreach ($this->answers($old->id) as $usrId => $a) {
                $kept = array_values(array_intersect($a['choices'], $ids));
                if (!$multi) {
                    $kept = array_slice($kept, 0, 1);
                }
                if ($kept !== $a['choices']) {
                    $this->vote($old->id, $usrId, $kept, $a['comment'], false);
                }
            }
            return $old->id;
        }
        $id = $this->db->nextId('xsa_poll');
        $this->db->insert('xsa_poll', $values + [
            'id' => ['integer', $id],
            'obj_id' => ['integer', $objId],
            'reminded' => ['integer', 0],
            'created_by' => ['integer', $userId],
            'created' => ['integer', time()],
            'sent' => ['integer', 0],
        ]);
        return $id;
    }

    public function setSent(int $id): void
    {
        $this->db->update('xsa_poll', ['sent' => ['integer', time()]], ['id' => ['integer', $id]]);
    }

    public function setReminded(int $id): void
    {
        $this->db->update('xsa_poll', ['reminded' => ['integer', time()]], ['id' => ['integer', $id]]);
    }

    /** @return array<int, array{choices: list<int>, comment: string, changed: int}> usr id => answer */
    public function answers(int $pollId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_poll_answer WHERE poll_id = %s', ['integer'], [$pollId]);
        $answers = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $choices = json_decode((string) $row['choices'], true);
            $answers[(int) $row['usr_id']] = [
                'choices' => is_array($choices) ? array_values(array_map('intval', $choices)) : [],
                'comment' => (string) ($row['comment'] ?? ''),
                'changed' => (int) $row['changed'],
            ];
        }
        return $answers;
    }

    /**
     * Saves the answer of a teacher. $touch false: only the choices were
     * cleaned after a change of the poll (the time of the vote stays).
     *
     * @param list<int> $choices
     */
    public function vote(int $pollId, int $usrId, array $choices, string $comment, bool $touch = true): void
    {
        $values = [
            'choices' => ['text', json_encode(array_values($choices), JSON_THROW_ON_ERROR)],
            'comment' => ['clob', mb_substr(trim($comment), 0, 4000)],
        ];
        $key = ['poll_id' => ['integer', $pollId], 'usr_id' => ['integer', $usrId]];
        if (!$touch) {
            $this->db->update('xsa_poll_answer', $values, $key);
            return;
        }
        $this->db->replace('xsa_poll_answer', $key, $values + ['changed' => ['integer', time()]]);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_poll_answer WHERE poll_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM xsa_poll WHERE id = %s', ['integer'], [$id]);
    }

    public function deleteByObject(int $objId): void
    {
        foreach ($this->byObject($objId) as $poll) {
            $this->delete($poll->id);
        }
    }

    /** @param array<string, mixed> $row */
    private static function toPoll(array $row): Poll
    {
        $options = json_decode((string) ($row['options'] ?? ''), true);
        $list = [];
        foreach (is_array($options) ? $options : [] as $o) {
            if (is_array($o) && isset($o['id'], $o['title'])) {
                $list[] = ['id' => (int) $o['id'], 'title' => (string) $o['title']];
            }
        }
        return new Poll(
            (int) $row['id'],
            (int) $row['obj_id'],
            (string) $row['question'],
            $list,
            (int) $row['multi'] === 1,
            $row['deadline'] !== null && $row['deadline'] !== '' ? substr((string) $row['deadline'], 0, 10) : null,
            (int) $row['remind_days'],
            (int) $row['reminded'],
            $row['delete_days'] !== null ? (int) $row['delete_days'] : null,
            (int) $row['created_by'],
            (int) $row['created'],
            (int) $row['sent'],
            self::voters($row['voters'] ?? null)
        );
    }

    /** @return list<int>|null null: no choice saved (the whole Kollegium) */
    private static function voters(mixed $raw): ?array
    {
        $list = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($list) ? array_values(array_map('intval', $list)) : null;
    }
}
