<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/**
 * Messages of the teachers (xsa_feedback). They belong to the plugin, not
 * to an object: the object they were written in is not stored, because it
 * would name the class.
 */
final class FeedbackRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function add(int $usrId, string $kind, string $page, string $version, string $message): int
    {
        $id = (int) $this->db->nextId('xsa_feedback');
        $this->db->insert('xsa_feedback', [
            'id' => ['integer', $id],
            'usr_id' => ['integer', $usrId],
            'kind' => ['text', in_array($kind, Feedback::KINDS, true) ? $kind : Feedback::KINDS[0]],
            'page' => ['text', $page],
            'version' => ['text', mb_substr($version, 0, 20)],
            'message' => ['clob', mb_substr($message, 0, Feedback::MAX_LENGTH)],
            'state' => ['text', Feedback::NEW],
            'answer' => ['clob', ''],
            'created' => ['integer', time()],
        ]);
        return $id;
    }

    public function get(int $id): ?Feedback
    {
        $set = $this->db->queryF('SELECT * FROM xsa_feedback WHERE id = %s', ['integer'], [$id]);
        $row = $this->db->fetchAssoc($set);
        return $row ? self::toFeedback($row) : null;
    }

    /**
     * @param list<string> $states empty: all
     * @return list<Feedback> newest first
     */
    public function byState(array $states = []): array
    {
        $where = $states === [] ? '' : ' WHERE ' . $this->db->in('state', $states, false, 'text');
        return $this->fetch($this->db->query('SELECT * FROM xsa_feedback' . $where . ' ORDER BY created DESC, id DESC'));
    }

    /** @return list<Feedback> newest first */
    public function byUser(int $usrId): array
    {
        return $this->fetch($this->db->queryF('SELECT * FROM xsa_feedback WHERE usr_id = %s ORDER BY created DESC, id DESC', ['integer'], [$usrId]));
    }

    public function countNew(): int
    {
        $set = $this->db->queryF('SELECT COUNT(*) cnt FROM xsa_feedback WHERE state = %s', ['text'], [Feedback::NEW]);
        return (int) ($this->db->fetchAssoc($set)['cnt'] ?? 0);
    }

    public function update(int $id, string $state, string $answer): void
    {
        if (!in_array($state, Feedback::STATES, true)) {
            return;
        }
        $this->db->update('xsa_feedback', [
            'state' => ['text', $state],
            'answer' => ['clob', mb_substr($answer, 0, Feedback::MAX_LENGTH)],
        ], ['id' => ['integer', $id]]);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF('DELETE FROM xsa_feedback WHERE id = %s', ['integer'], [$id]);
    }

    /** @return list<Feedback> */
    private function fetch(\ilDBStatement $set): array
    {
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = self::toFeedback($row);
        }
        return $list;
    }

    /** @param array<string, mixed> $row */
    private static function toFeedback(array $row): Feedback
    {
        return new Feedback(
            (int) $row['id'],
            (int) $row['usr_id'],
            (string) $row['kind'],
            (string) ($row['page'] ?? ''),
            (string) ($row['version'] ?? ''),
            (string) ($row['message'] ?? ''),
            (string) $row['state'],
            (string) ($row['answer'] ?? ''),
            (int) $row['created']
        );
    }
}
