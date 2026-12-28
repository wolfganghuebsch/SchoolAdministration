<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/**
 * Procedures (xsa_abs_case) and their letters (xsa_abs_letter). Every
 * method that takes an id also takes the class (entry) and checks it, so
 * a procedure of another class is never read or changed.
 */
final class ProcedureRepository
{
    private const CASES = 'xsa_abs_case';
    private const LETTERS = 'xsa_abs_letter';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId, int $id): ?Procedure
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::CASES . ' WHERE id = %s AND entry_id = %s', ['integer', 'integer'], [$id, $entryId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toProcedure($row) : null;
    }

    /** @return list<Procedure> newest first */
    public function byClass(int $entryId, ?string $status = null): array
    {
        $sql = 'SELECT * FROM ' . self::CASES . ' WHERE entry_id = ' . $this->db->quote($entryId, 'integer');
        if ($status !== null) {
            $sql .= ' AND status = ' . $this->db->quote($status, 'text');
        }
        $set = $this->db->query($sql . ' ORDER BY created DESC');
        $result = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $result[] = $this->toProcedure($row);
        }
        return $result;
    }

    /** @return list<Procedure> open and paused procedures of a class */
    public function running(int $entryId): array
    {
        return array_values(array_filter($this->byClass($entryId), static fn(Procedure $p): bool => $p->isRunning()));
    }

    /** The running (open or paused) procedure of a student, if any. */
    public function openFor(int $entryId, int $studentId): ?Procedure
    {
        foreach ($this->running($entryId) as $p) {
            if ($p->studentId === $studentId) {
                return $p;
            }
        }
        return null;
    }

    public function create(int $entryId, int $studentId, int $userId): Procedure
    {
        $id = (int) $this->db->nextId(self::CASES);
        $now = time();
        $this->db->insert(self::CASES, [
            'id' => ['integer', $id],
            'entry_id' => ['integer', $entryId],
            'student_id' => ['integer', $studentId],
            'status' => ['text', Procedure::OPEN],
            'corrections' => ['clob', '{}'],
            'created' => ['integer', $now],
            'created_by' => ['integer', $userId],
            'updated' => ['integer', $now],
        ]);
        return new Procedure($id, $entryId, $studentId, Procedure::OPEN, [], $now, $userId, $now);
    }

    public function save(Procedure $p): void
    {
        // the day of closing counts for the retention: kept on later saves
        $closed = 0;
        if ($p->status === Procedure::CLOSED) {
            $row = $this->db->fetchAssoc($this->db->queryF('SELECT closed FROM ' . self::CASES . ' WHERE id = %s', ['integer'], [$p->id]));
            $closed = (int) ($row['closed'] ?? 0) ?: time();
        }
        $this->db->update(self::CASES, [
            'status' => ['text', $p->status],
            'corrections' => ['clob', json_encode($p->corrections, JSON_UNESCAPED_UNICODE)],
            'updated' => ['integer', time()],
            'closed' => ['integer', $closed],
            'resubmit_date' => ['text', $p->resubmitDay() !== null ? $p->resubmitDate : ''],
            'resubmit_note' => ['clob', $p->resubmitNote],
        ], ['id' => ['integer', $p->id], 'entry_id' => ['integer', $p->entryId]]);
    }

    /** @return list<ProcedureLetter> oldest first */
    public function letters(Procedure $p): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::LETTERS . ' WHERE case_id = %s ORDER BY created, id', ['integer'], [$p->id]);
        $result = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $result[] = $this->toLetter($row);
        }
        return $result;
    }

    public function letter(Procedure $p, int $id): ?ProcedureLetter
    {
        foreach ($this->letters($p) as $letter) {
            if ($letter->id === $id) {
                return $letter;
            }
        }
        return null;
    }

    /** The procedure of a letter, checked against the class. */
    public function procedureOfLetter(int $entryId, int $letterId): ?Procedure
    {
        $set = $this->db->queryF('SELECT case_id FROM ' . self::LETTERS . ' WHERE id = %s', ['integer'], [$letterId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->get($entryId, (int) $row['case_id']) : null;
    }

    public function saveLetter(ProcedureLetter $l, int $userId): int
    {
        $values = [
            'stage_id' => ['integer', $l->stageId],
            'age_group' => ['text', $l->group],
            'position' => ['integer', $l->position],
            'stage_title' => ['text', mb_substr($l->stageTitle, 0, 255)],
            'status' => ['text', $l->status],
            'letter_date' => ['text', $l->letterDate],
            'sent_date' => ['text', $l->sentDate],
            'absences' => ['clob', $l->absences],
            'partial' => ['clob', $l->partial],
            'recipient' => ['text', $l->recipient],
            'salutation' => ['text', $l->salutation],
            'corrections' => ['clob', json_encode($l->corrections, JSON_UNESCAPED_UNICODE)],
            'kind' => ['text', $l->kind],
            'note' => ['clob', $l->note],
            'participants' => ['text', mb_substr($l->participants, 0, 255)],
            'person_id' => ['integer', $l->personId],
            'step_time' => ['text', preg_match('/^\d{2}:\d{2}$/', $l->time) === 1 ? $l->time : ''],
            'updated' => ['integer', time()],
        ];
        if ($l->id > 0) {
            $this->db->update(self::LETTERS, $values, ['id' => ['integer', $l->id], 'case_id' => ['integer', $l->caseId]]);
            $id = $l->id;
        } else {
            $id = (int) $this->db->nextId(self::LETTERS);
            $this->db->insert(self::LETTERS, $values + [
                'id' => ['integer', $id],
                'case_id' => ['integer', $l->caseId],
                'created' => ['integer', time()],
                'created_by' => ['integer', $userId],
            ]);
        }
        $this->db->manipulateF('UPDATE ' . self::CASES . ' SET updated = %s WHERE id = %s', ['integer', 'integer'], [time(), $l->caseId]);
        return $id;
    }

    /** A recorded step that is not a letter (contact, talk, own step) may be deleted. */
    public function deleteStep(ProcedureLetter $l): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::LETTERS . ' WHERE id = %s AND case_id = %s AND kind <> %s',
            ['integer', 'integer', 'text'],
            [$l->id, $l->caseId, 'letter']
        );
    }

    /** Only drafts are deleted; a sent letter is cancelled instead. */
    public function deleteDraft(ProcedureLetter $l): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::LETTERS . ' WHERE id = %s AND case_id = %s AND status = %s',
            ['integer', 'integer', 'text'],
            [$l->id, $l->caseId, ProcedureLetter::DRAFT]
        );
    }

    /** All procedures and letters of a class (class deleted). */
    /** A procedure with all its entries (retention; attachments are removed before). */
    public function deleteCase(int $caseId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::LETTERS . ' WHERE case_id = %s', ['integer'], [$caseId]);
        $this->db->manipulateF('DELETE FROM ' . self::CASES . ' WHERE id = %s', ['integer'], [$caseId]);
    }

    public function deleteClass(int $entryId): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::LETTERS . ' WHERE case_id IN (SELECT id FROM ' . self::CASES . ' WHERE entry_id = %s)',
            ['integer'],
            [$entryId]
        );
        $this->db->manipulateF('DELETE FROM ' . self::CASES . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    /** @param array<string, mixed> $row */
    private function toProcedure(array $row): Procedure
    {
        $corrections = json_decode((string) ($row['corrections'] ?? ''), true);
        return new Procedure(
            (int) $row['id'],
            (int) $row['entry_id'],
            (int) $row['student_id'],
            (string) $row['status'],
            is_array($corrections) ? array_map('strval', $corrections) : [],
            (int) $row['created'],
            (int) $row['created_by'],
            (int) $row['updated'],
            (string) ($row['resubmit_date'] ?? ''),
            (string) ($row['resubmit_note'] ?? '')
        );
    }

    /** @param array<string, mixed> $row */
    private function toLetter(array $row): ProcedureLetter
    {
        $corrections = json_decode((string) ($row['corrections'] ?? ''), true);
        return new ProcedureLetter(
            (int) $row['id'],
            (int) $row['case_id'],
            (int) $row['stage_id'],
            (string) $row['age_group'],
            (int) $row['position'],
            (string) ($row['stage_title'] ?? ''),
            (string) $row['status'],
            (string) ($row['letter_date'] ?? ''),
            (string) ($row['sent_date'] ?? ''),
            (string) ($row['absences'] ?? ''),
            (string) ($row['partial'] ?? ''),
            (string) $row['recipient'],
            (string) $row['salutation'],
            is_array($corrections) ? array_map('strval', $corrections) : [],
            (int) $row['created'],
            (int) $row['created_by'],
            (string) ($row['kind'] ?? 'letter'),
            (string) ($row['note'] ?? ''),
            (string) ($row['participants'] ?? ''),
            (int) ($row['person_id'] ?? 0),
            (string) ($row['step_time'] ?? '')
        );
    }
}
