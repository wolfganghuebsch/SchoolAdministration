<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use ILIAS\FileUpload\DTO\UploadResult;
use ILIAS\ResourceStorage\Services as ResourceStorage;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;

/**
 * Finished letters a teacher uploads for documentation (user decision
 * 2026-12-27, "man kann aber den fertigen brief zu dokuzwecken hochladen",
 * "das sollte immer möglich sein"): any letter, at any time, filed under
 * one student of the class list. They only add to what the plugin keeps of
 * a letter sent, and never replace it. The bytes live in the ILIAS resource
 * storage. They go by hand, with the class list or the object, and with
 * the retention of Modules › Brief schreiben.
 */
final class FiledLetters
{
    private const TABLE = 'xsa_letter_file';
    public const SUFFIXES = ['docx', 'doc', 'pdf'];

    public function __construct(private readonly \ilDBInterface $db, private readonly ResourceStorage $irss, private readonly int $objId)
    {
    }

    /**
     * Newest letter first.
     *
     * @param list<int> $studentIds
     * @return list<array{id: int, student: int, rid: string, title: string, date: string, created: int}>
     */
    public function of(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        return $this->rows('obj_id = ' . $this->db->quote($this->objId, 'integer') . ' AND ' . $this->db->in('student_id', $studentIds, false, 'integer'));
    }

    /** Word or PDF; the size is limited by ILIAS. */
    public static function allowed(string $name, int $size): bool
    {
        return $size > 0 && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::SUFFIXES, true);
    }

    /** @param string $date day of the letter, Y-m-d */
    public function add(int $studentId, UploadResult $file, string $date, int $userId): void
    {
        $rid = $this->irss->manage()->upload($file, new FiledLetterStakeholder())->serialize();
        $this->db->insert(self::TABLE, [
            'id' => ['integer', (int) $this->db->nextId(self::TABLE)],
            'obj_id' => ['integer', $this->objId],
            'student_id' => ['integer', $studentId],
            'rid' => ['text', $rid],
            'title' => ['text', mb_substr($file->getName(), 0, 255)],
            'letter_date' => ['text', $date],
            'created' => ['integer', time()],
            'created_by' => ['integer', $userId],
        ]);
    }

    /** @param array{rid: string, title: string} $letter */
    public function deliver(array $letter): void
    {
        $id = $this->irss->manage()->find($letter['rid']);
        if ($id !== null) {
            $this->irss->consume()->download($id)->overrideFileName($letter['title'])->run();
        }
    }

    /** @param array{id: int, rid: string} $letter */
    public function delete(array $letter): void
    {
        $id = $this->irss->manage()->find($letter['rid']);
        if ($id !== null) {
            $this->irss->manage()->remove($id, new FiledLetterStakeholder());
        }
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$letter['id']]);
    }

    /** Everything of the object: it or its class list is deleted. */
    public function deleteAll(): void
    {
        foreach ($this->rows('obj_id = ' . $this->db->quote($this->objId, 'integer')) as $letter) {
            $this->delete($letter);
        }
    }

    /**
     * Daily, in the data protection cron: filed longer ago than closed
     * procedures are kept (only while automatic deletion is on).
     *
     * @return int deleted letters
     */
    public static function purge(\ilDBInterface $db, ResourceStorage $irss, AbsentSettings $settings, ?int $now = null): int
    {
        if (!$settings->keepOn()) {
            return 0;
        }
        $all = new self($db, $irss, 0);
        $due = $all->rows('created < ' . $db->quote(($now ?? time()) - $settings->keepCaseDays() * 86400, 'integer'));
        foreach ($due as $letter) {
            $all->delete($letter);
        }
        return count($due);
    }

    /** @return list<array{id: int, student: int, rid: string, title: string, date: string, created: int}> */
    private function rows(string $where): array
    {
        $set = $this->db->query('SELECT * FROM ' . self::TABLE . ' WHERE ' . $where . ' ORDER BY letter_date DESC, id DESC');
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'student' => (int) $row['student_id'],
                'rid' => (string) $row['rid'],
                'title' => (string) $row['title'],
                'date' => (string) $row['letter_date'],
                'created' => (int) $row['created'],
            ];
        }
        return $rows;
    }
}
