<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Übersicht › Zusammenfassung (user decision 2026-12-18): own columns of an
 * object (xsa_sum_col) and one free text per student and column
 * (xsa_sum_cell, with who changed it last and when). Deleted by hand or
 * with the object.
 */
final class SummaryRepository
{
    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** @return array<int, string> column id => title, in their order */
    public function columns(): array
    {
        $set = $this->db->queryF('SELECT id, title FROM xsa_sum_col WHERE obj_id = %s ORDER BY sort, id', ['integer'], [$this->objId]);
        $columns = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $columns[(int) $row['id']] = (string) ($row['title'] ?? '');
        }
        return $columns;
    }

    public function addColumn(string $title): int
    {
        $id = (int) $this->db->nextId('xsa_sum_col');
        $set = $this->db->queryF('SELECT MAX(sort) m FROM xsa_sum_col WHERE obj_id = %s', ['integer'], [$this->objId]);
        $row = $this->db->fetchAssoc($set);
        $this->db->insert('xsa_sum_col', [
            'id' => ['integer', $id],
            'obj_id' => ['integer', $this->objId],
            'title' => ['text', mb_substr(trim($title), 0, 255)],
            'sort' => ['integer', (int) ($row['m'] ?? 0) + 1],
        ]);
        return $id;
    }

    public function renameColumn(int $id, string $title): void
    {
        $this->db->update('xsa_sum_col', ['title' => ['text', mb_substr(trim($title), 0, 255)]], ['id' => ['integer', $id], 'obj_id' => ['integer', $this->objId]]);
    }

    /** One place to the left. */
    public function moveLeft(int $id): void
    {
        $ids = array_keys($this->columns());
        $pos = array_search($id, $ids, true);
        if ($pos === false || $pos === 0) {
            return;
        }
        [$ids[$pos - 1], $ids[$pos]] = [$ids[$pos], $ids[$pos - 1]];
        foreach ($ids as $i => $colId) {
            $this->db->update('xsa_sum_col', ['sort' => ['integer', $i + 1]], ['id' => ['integer', $colId]]);
        }
    }

    public function deleteColumn(int $id): void
    {
        if (!array_key_exists($id, $this->columns())) {
            return;
        }
        $this->db->manipulateF('DELETE FROM xsa_sum_cell WHERE col_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM xsa_sum_col WHERE id = %s', ['integer'], [$id]);
    }

    /** @return array<int, array<int, array{text: string, by: int, at: int}>> column id => student id => cell */
    public function cells(): array
    {
        $ids = array_keys($this->columns());
        if ($ids === []) {
            return [];
        }
        $set = $this->db->query('SELECT * FROM xsa_sum_cell WHERE ' . $this->db->in('col_id', $ids, false, 'integer'));
        $cells = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $cells[(int) $row['col_id']][(int) $row['student_id']] = [
                'text' => (string) ($row['content'] ?? ''),
                'by' => (int) $row['changed_by'],
                'at' => (int) $row['changed_at'],
            ];
        }
        return $cells;
    }

    /** Number of filled cells of a column. */
    public function filled(int $colId): int
    {
        $set = $this->db->queryF("SELECT COUNT(*) n FROM xsa_sum_cell WHERE col_id = %s AND content <> ''", ['integer'], [$colId]);
        $row = $this->db->fetchAssoc($set);
        return (int) ($row['n'] ?? 0);
    }

    public function setCell(int $colId, int $studentId, string $text, int $userId): void
    {
        $text = mb_substr(trim($text), 0, 1000);
        if ($text === '') {
            $this->db->manipulateF('DELETE FROM xsa_sum_cell WHERE col_id = %s AND student_id = %s', ['integer', 'integer'], [$colId, $studentId]);
            return;
        }
        $this->db->replace('xsa_sum_cell', ['col_id' => ['integer', $colId], 'student_id' => ['integer', $studentId]], [
            'content' => ['text', $text],
            'changed_by' => ['integer', $userId],
            'changed_at' => ['integer', time()],
        ]);
    }

    public function deleteAll(): void
    {
        foreach (array_keys($this->columns()) as $id) {
            $this->db->manipulateF('DELETE FROM xsa_sum_cell WHERE col_id = %s', ['integer'], [$id]);
        }
        $this->db->manipulateF('DELETE FROM xsa_sum_col WHERE obj_id = %s', ['integer'], [$this->objId]);
    }
}
