<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

/**
 * Klassengeschäfte (xsa_sbm), their columns (xsa_sbm_col), the ticks
 * (xsa_sbm_check: who ticked, when) and notes (xsa_sbm_note). Nothing is deleted automatically: the ticks document the
 * submission (user decision 2026-12-17); deleted only with the entry.
 */
final class SubmissionRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): ?Submission
    {
        $set = $this->db->queryF('SELECT * FROM xsa_sbm WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? self::toSubmission($row) : null;
    }

    /** @return list<Submission> all (cron job) */
    public function all(): array
    {
        $set = $this->db->query('SELECT * FROM xsa_sbm');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = self::toSubmission($row);
        }
        return $list;
    }

    public function save(Submission $s): void
    {
        $this->db->replace('xsa_sbm', ['entry_id' => ['integer', $s->entryId]], [
            'created_by' => ['integer', $s->createdBy],
            'deadline' => ['date', $s->deadline],
            'remind_days' => ['integer', max(0, $s->remindDays)],
            'reminded' => ['integer', $s->reminded],
            'parents' => ['integer', $s->parents ? 1 : 0],
            'file_rid' => ['text', $s->fileRid],
            'sent' => ['integer', $s->sent],
        ]);
    }

    // ---------------------------------------------------------------------
    // Columns
    // ---------------------------------------------------------------------

    /**
     * The columns in their order; a Klassengeschäft made before there were
     * columns has the one column 0 ("Abgegeben").
     *
     * @return list<Column>
     */
    public function columns(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_sbm_col WHERE entry_id = %s ORDER BY pos, id', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = new Column((int) $row['id'], $entryId, (int) $row['pos'], (string) $row['title'], (string) $row['kind']);
        }
        return $list !== [] ? $list : [new Column(0, $entryId, 0, '')];
    }

    public function addColumn(int $entryId, int $pos, string $title, string $kind): int
    {
        $id = (int) $this->db->nextId('xsa_sbm_col');
        $this->db->insert('xsa_sbm_col', [
            'id' => ['integer', $id],
            'entry_id' => ['integer', $entryId],
            'pos' => ['integer', $pos],
            'title' => ['text', mb_substr($title, 0, 255)],
            'kind' => ['text', Column::kind($kind)],
        ]);
        return $id;
    }

    /**
     * Saves the columns as set up: known ids are changed, id 0 (the column
     * of an old Klassengeschäft) becomes a real column with its ticks, new
     * rows (id null) are added, columns left out are deleted with their
     * ticks and notes. A column with entries keeps its kind (user decision
     * 2026-12-18: else everybody would be "open" again).
     *
     * @param list<array{id: ?int, title: string, kind: string}> $rows
     */
    public function saveColumns(int $entryId, array $rows): void
    {
        $existing = [];
        foreach ($this->columns($entryId) as $c) {
            $existing[$c->id] = $c;
        }
        $counts = $this->entryCounts($entryId);
        $kept = [];
        foreach (array_values($rows) as $pos => $row) {
            $id = $row['id'];
            $kind = Column::kind($row['kind']);
            if ($id !== null && isset($existing[$id]) && ($counts[$id] ?? 0) > 0) {
                $kind = $existing[$id]->kind;
            }
            if ($id === 0 && isset($existing[0])) {
                $new = $this->addColumn($entryId, $pos, $row['title'], $kind);
                $this->db->manipulateF('UPDATE xsa_sbm_check SET col_id = %s WHERE entry_id = %s AND col_id = 0', ['integer', 'integer'], [$new, $entryId]);
                $kept[0] = true;
            } elseif ($id !== null && $id > 0 && isset($existing[$id])) {
                $this->db->update('xsa_sbm_col', [
                    'pos' => ['integer', $pos],
                    'title' => ['text', mb_substr($row['title'], 0, 255)],
                    'kind' => ['text', $kind],
                ], ['id' => ['integer', $id]]);
                $kept[$id] = true;
            } else {
                $this->addColumn($entryId, $pos, $row['title'], $kind);
            }
        }
        foreach (array_keys($existing) as $id) {
            if (!isset($kept[$id])) {
                $this->deleteColumn($entryId, $id);
            }
        }
    }

    /** @return array<int, int> column id => number of ticks and texts */
    public function entryCounts(int $entryId): array
    {
        $counts = [];
        foreach (['xsa_sbm_check', 'xsa_sbm_note'] as $table) {
            $set = $this->db->queryF('SELECT col_id, COUNT(*) n FROM ' . $table . ' WHERE entry_id = %s GROUP BY col_id', ['integer'], [$entryId]);
            while ($row = $this->db->fetchAssoc($set)) {
                $counts[(int) $row['col_id']] = ($counts[(int) $row['col_id']] ?? 0) + (int) $row['n'];
            }
        }
        return $counts;
    }

    /**
     * Columns with entries the rows leave out (they would be deleted with
     * their ticks and texts: asked first, user decision 2026-12-18).
     *
     * @param list<array{id: ?int, title: string, kind: string}> $rows
     * @return list<array{title: string, count: int}>
     */
    public function removedWithEntries(int $entryId, array $rows, string $defaultTitle): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $kept[$row['id']] = true;
            }
        }
        $counts = $this->entryCounts($entryId);
        $removed = [];
        foreach ($this->columns($entryId) as $c) {
            if (!isset($kept[$c->id]) && ($counts[$c->id] ?? 0) > 0) {
                $removed[] = ['title' => $c->label($defaultTitle), 'count' => $counts[$c->id]];
            }
        }
        return $removed;
    }

    private function deleteColumn(int $entryId, int $colId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_sbm_check WHERE entry_id = %s AND col_id = %s', ['integer', 'integer'], [$entryId, $colId]);
        $this->db->manipulateF('DELETE FROM xsa_sbm_note WHERE entry_id = %s AND col_id = %s', ['integer', 'integer'], [$entryId, $colId]);
        $this->db->manipulateF('DELETE FROM xsa_sbm_col WHERE entry_id = %s AND id = %s', ['integer', 'integer'], [$entryId, $colId]);
    }

    // ---------------------------------------------------------------------
    // Ticks and notes
    // ---------------------------------------------------------------------

    /** @return array<int, array<int, array{done_at: int, done_by: int}>> column id => student id => tick */
    public function ticks(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_sbm_check WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['col_id']][(int) $row['student_id']] = ['done_at' => (int) $row['done_at'], 'done_by' => (int) $row['done_by']];
        }
        return $list;
    }

    public function countTicks(int $entryId): int
    {
        $set = $this->db->queryF('SELECT COUNT(*) n FROM xsa_sbm_check WHERE entry_id = %s', ['integer'], [$entryId]);
        return (int) ($this->db->fetchAssoc($set)['n'] ?? 0);
    }

    public function tick(int $entryId, int $colId, int $studentId, int $by): void
    {
        $this->db->replace('xsa_sbm_check', [
            'entry_id' => ['integer', $entryId],
            'col_id' => ['integer', $colId],
            'student_id' => ['integer', $studentId],
        ], [
            'done_at' => ['integer', time()],
            'done_by' => ['integer', $by],
        ]);
    }

    public function untick(int $entryId, int $colId, int $studentId): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_sbm_check WHERE entry_id = %s AND col_id = %s AND student_id = %s',
            ['integer', 'integer', 'integer'],
            [$entryId, $colId, $studentId]
        );
    }

    /** @return array<int, array<int, string>> column id => student id => note */
    public function notes(int $entryId): array
    {
        $set = $this->db->queryF('SELECT col_id, student_id, note FROM xsa_sbm_note WHERE entry_id = %s', ['integer'], [$entryId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[(int) $row['col_id']][(int) $row['student_id']] = (string) $row['note'];
        }
        return $list;
    }

    /** An empty note is removed. */
    public function setNote(int $entryId, int $colId, int $studentId, string $note, int $by): void
    {
        $key = ['entry_id' => ['integer', $entryId], 'col_id' => ['integer', $colId], 'student_id' => ['integer', $studentId]];
        if (trim($note) === '') {
            $this->db->manipulateF(
                'DELETE FROM xsa_sbm_note WHERE entry_id = %s AND col_id = %s AND student_id = %s',
                ['integer', 'integer', 'integer'],
                [$entryId, $colId, $studentId]
            );
            return;
        }
        $this->db->replace('xsa_sbm_note', $key, [
            'note' => ['text', mb_substr(trim($note), 0, 1000)],
            'changed' => ['integer', time()],
            'changed_by' => ['integer', $by],
        ]);
    }

    public function delete(int $entryId): void
    {
        foreach (['xsa_sbm_check', 'xsa_sbm_note', 'xsa_sbm_col', 'xsa_sbm'] as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function toSubmission(array $row): Submission
    {
        return new Submission(
            (int) $row['entry_id'],
            (int) $row['created_by'],
            $row['deadline'] !== null && $row['deadline'] !== '' ? substr((string) $row['deadline'], 0, 10) : null,
            (int) $row['remind_days'],
            (int) $row['reminded'],
            (int) $row['parents'] === 1,
            (string) ($row['file_rid'] ?? ''),
            (int) $row['sent']
        );
    }
}
