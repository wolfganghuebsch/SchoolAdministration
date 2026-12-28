<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Findings of "Lücken finden" hidden by hand ("Ausblenden"): a finding
 * stays hidden only while its value is the same (a hash of the value, the
 * value itself is not stored twice). "Wieder anzeigen" removes the entry.
 */
final class GapIgnores
{
    public const TABLE = 'xsa_school_ignore';

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    public static function key(int $student, string $item, string $rule, string $value): string
    {
        return $student . '|' . $item . '|' . $rule . '|' . sha1(trim($value));
    }

    /** @return array<string, true> keys of the hidden findings */
    public function keys(): array
    {
        $set = $this->db->queryF('SELECT student_id, item, rule, value_hash FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
        $keys = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $keys[$row['student_id'] . '|' . $row['item'] . '|' . $row['rule'] . '|' . $row['value_hash']] = true;
        }
        return $keys;
    }

    public function hide(int $student, string $item, string $rule, string $value, int $userId): void
    {
        $this->show($student, $item, $rule);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', (int) $this->db->nextId(self::TABLE)],
            'obj_id' => ['integer', $this->objId],
            'student_id' => ['integer', $student],
            'item' => ['text', mb_substr($item, 0, 200)],
            'rule' => ['text', mb_substr($rule, 0, 30)],
            'value_hash' => ['text', sha1(trim($value))],
            'user_id' => ['integer', $userId],
            'created' => ['integer', time()],
        ]);
    }

    public function show(int $student, string $item, string $rule): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s AND student_id = %s AND item = %s AND rule = %s',
            ['integer', 'integer', 'text', 'text'],
            [$this->objId, $student, $item, $rule]
        );
    }

    public function deleteAll(): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
    }
}
