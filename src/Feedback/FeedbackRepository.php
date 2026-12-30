<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/**
 * Messages of all persons (xsa_feedback). They belong to the plugin, not
 * to an object: the object they were written in is not stored, because it
 * would name the class.
 */
final class FeedbackRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function add(int $usrId, string $kind, string $page, string $version, string $message, string $area): int
    {
        $id = (int) $this->db->nextId('xsa_feedback');
        $this->db->insert('xsa_feedback', [
            'id' => ['integer', $id],
            'usr_id' => ['integer', $usrId],
            'kind' => ['text', in_array($kind, Feedback::KINDS, true) ? $kind : Feedback::KINDS[0]],
            'area' => ['text', in_array($area, Feedback::AREAS, true) ? $area : Feedback::ILIAS],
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
     * @param string       $area   '': all
     * @return list<Feedback> newest first
     */
    public function byState(array $states = [], string $area = ''): array
    {
        $where = array_filter([
            $states === [] ? '' : $this->db->in('state', $states, false, 'text'),
            $area === '' ? '' : 'area = ' . $this->db->quote($area, 'text'),
        ]);
        $where = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        return $this->fetch($this->db->query('SELECT * FROM xsa_feedback' . $where . ' ORDER BY created DESC, id DESC'));
    }

    /** @return list<Feedback> newest first */
    public function byUser(int $usrId): array
    {
        return $this->fetch($this->db->queryF('SELECT * FROM xsa_feedback WHERE usr_id = %s ORDER BY created DESC, id DESC', ['integer'], [$usrId]));
    }

    public function countSince(int $usrId, int $time): int
    {
        $set = $this->db->queryF('SELECT COUNT(*) cnt FROM xsa_feedback WHERE usr_id = %s AND created > %s', ['integer', 'integer'], [$usrId, $time]);
        return (int) ($this->db->fetchAssoc($set)['cnt'] ?? 0);
    }

    public function countNew(): int
    {
        $set = $this->db->queryF('SELECT COUNT(*) cnt FROM xsa_feedback WHERE state = %s', ['text'], [Feedback::NEW]);
        return (int) ($this->db->fetchAssoc($set)['cnt'] ?? 0);
    }

    /** @return int id of the newest message nobody has opened yet, 0 = none */
    public function newestNew(): int
    {
        $set = $this->db->queryF('SELECT MAX(id) newest FROM xsa_feedback WHERE state = %s', ['text'], [Feedback::NEW]);
        return (int) ($this->db->fetchAssoc($set)['newest'] ?? 0);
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
            (int) $row['created'],
            (string) $row['area']
        );
    }
}
