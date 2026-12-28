<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\TrashPurge;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;

/**
 * The other classes (objects) of a consultation day (user decision
 * 2026-12-26). The day stays in the object it was made in; another class
 * takes part only after one of its class teachers agreed. Only then the day
 * reads its students. A class that was asked or declined gives nothing.
 */
final class DayClasses
{
    public const TABLE = 'xsa_tcd_class';

    public const ASKED = 'asked';
    public const ACCEPTED = 'accepted';
    public const DECLINED = 'declined';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * The other classes of a day; objects in the trash are left out.
     *
     * @return array<int, array{state: string, asked_by: int, asked_at: int, answered_by: int, answered_at: int}> obj id => state
     */
    public function byEntry(int $entryId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY asked_at, obj_id', ['integer'], [$entryId]);
        $classes = [];
        while ($row = $this->db->fetchAssoc($set)) {
            if (TrashPurge::isAlive((int) $row['obj_id'])) {
                $classes[(int) $row['obj_id']] = self::toState($row);
            }
        }
        return $classes;
    }

    /** @return array{state: string, asked_by: int, asked_at: int, answered_by: int, answered_at: int}|null */
    public function get(int $entryId, int $objId): ?array
    {
        return $this->byEntry($entryId)[$objId] ?? null;
    }

    /** @return list<int> obj ids of the classes that agreed */
    public function accepted(int $entryId): array
    {
        return self::inState($this->byEntry($entryId), self::ACCEPTED);
    }

    /**
     * @param array<int, array{state: string}> $classes
     * @return list<int>
     */
    public static function inState(array $classes, string $state): array
    {
        return array_keys(array_filter($classes, static fn(array $c): bool => $c['state'] === $state));
    }

    /**
     * Days of other objects this class was asked for or takes part in.
     *
     * @return list<array{entry: Entry, state: string}>
     */
    public function daysOf(int $objId): array
    {
        $set = $this->db->queryF('SELECT entry_id, state FROM ' . self::TABLE . ' WHERE obj_id = %s ORDER BY entry_id', ['integer'], [$objId]);
        $entries = new EntryRepository($this->db);
        $days = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $entry = $entries->get((int) $row['entry_id'], $entries->objIdOf((int) $row['entry_id']));
            if ($entry !== null && $entry->online && $row['state'] !== self::DECLINED) {
                $days[] = ['entry' => $entry, 'state' => (string) $row['state']];
            }
        }
        return $days;
    }

    /** Asks a class (again); $accepted: the person is class teacher there and agrees with it. */
    public function ask(int $entryId, int $objId, int $usrId, bool $accepted): void
    {
        $now = time();
        $this->db->replace(self::TABLE, ['entry_id' => ['integer', $entryId], 'obj_id' => ['integer', $objId]], [
            'state' => ['text', $accepted ? self::ACCEPTED : self::ASKED],
            'asked_by' => ['integer', $usrId],
            'asked_at' => ['integer', $now],
            'answered_by' => ['integer', $accepted ? $usrId : 0],
            'answered_at' => ['integer', $accepted ? $now : 0],
        ]);
    }

    /** @param self::ACCEPTED|self::DECLINED $state */
    public function answer(int $entryId, int $objId, string $state, int $usrId): void
    {
        $this->db->update(self::TABLE, [
            'state' => ['text', $state],
            'answered_by' => ['integer', $usrId],
            'answered_at' => ['integer', time()],
        ], ['entry_id' => ['integer', $entryId], 'obj_id' => ['integer', $objId]]);
    }

    public function remove(int $entryId, int $objId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s AND obj_id = %s', ['integer', 'integer'], [$entryId, $objId]);
    }

    public function deleteEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    /** The class is deleted: it takes part nowhere any more. */
    public function deleteObject(int $objId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$objId]);
    }

    /**
     * Students without the details an invitation needs (name of the company
     * and its address, or its e-mail; the same of the parents on a day for
     * them, without the students who do not count there).
     *
     * @param list<Student> $students
     */
    public static function incomplete(array $students, string $inviteBy, string $audience = Audience::COMPANIES, ?\DateTimeInterface $day = null): int
    {
        if (Audience::isParents($audience)) {
            $day ??= new \DateTimeImmutable('today');
            $fields = $inviteBy === DaySettings::BY_MAIL ? ['@email'] : ['@street', '@postal_code', '@city'];
            return count(array_filter($students, static function (Student $s) use ($fields, $audience, $day): bool {
                $family = SchoolSource::family($s);
                return match (SchoolSource::part($s, $audience, $day)) {
                    SchoolSource::ADULT => false,
                    SchoolSource::NO_PARENTS => true,
                    default => array_filter($fields, static fn(string $f): bool => $family[$f] === '') !== [],
                };
            }));
        }
        $fields = ['c_name', ...DayGaps::required($inviteBy)];
        return count(array_filter($students, static function (Student $s) use ($fields): bool {
            foreach ($fields as $field) {
                if ($s->get($field) === '') {
                    return true;
                }
            }
            return false;
        }));
    }

    private static function toState(array $row): array
    {
        return [
            'state' => (string) $row['state'],
            'asked_by' => (int) $row['asked_by'],
            'asked_at' => (int) $row['asked_at'],
            'answered_by' => (int) $row['answered_by'],
            'answered_at' => (int) $row['answered_at'],
        ];
    }
}
