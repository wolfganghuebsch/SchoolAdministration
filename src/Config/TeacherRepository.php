<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;

/**
 * The teachers of one School Administration object, i.e. of one class
 * (tab "Verwaltung" › Kollegium): an ILIAS account and whether she is a
 * class teacher. Kept once for all modules of the object. Rows with obj_id 0
 * come from the old list of the administration and are taken over by the
 * first object that opens its list (adoptOld). An object that belongs to an
 * ILIAS group or course also has the teachers of that group, read live
 * (Hub\GroupStaff): "group" says that a person comes from there, "admin"
 * as an administrator, who is always a class teacher.
 */
final class TeacherRepository
{
    public const TABLE = 'xsa_teacher';

    /** @var array<int, array<int, array{usr_id: int, class_teacher: bool, group: string}>> */
    private static array $cache = [];

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** Old rows of the administration list (obj_id 0) become this object's, once, if it has none yet. */
    public function adoptOld(): void
    {
        if ($this->objId <= 0 || $this->all() !== [] || (new GroupLink($this->db))->isRestricted($this->objId)) {
            return;
        }
        $this->db->manipulateF('UPDATE ' . self::TABLE . ' SET obj_id = %s WHERE obj_id = 0', ['integer'], [$this->objId]);
        self::$cache = [];
    }

    /** @return array<int, array{usr_id: int, class_teacher: bool, group: string}> by user id */
    public function all(): array
    {
        return self::$cache[$this->objId] ??= self::merge(
            $this->stored(),
            GroupStaff::of((new GroupLink($this->db))->groupOf($this->objId))
        );
    }

    /**
     * The own list and the teachers of the group. An administrator of the
     * group is always a class teacher, a member can be made one by the slider.
     *
     * @param array<int, array{usr_id: int, class_teacher: bool, group: string}> $stored
     * @param array<int, bool> $group user id => administrator of the group
     * @return array<int, array{usr_id: int, class_teacher: bool, group: string}>
     */
    public static function merge(array $stored, array $group): array
    {
        foreach ($group as $usrId => $admin) {
            $stored[$usrId] = [
                'usr_id' => $usrId,
                'class_teacher' => $admin || ($stored[$usrId]['class_teacher'] ?? false),
                'group' => $admin ? 'admin' : 'member',
            ];
        }
        return $stored;
    }

    /** Forget what was read from the group or the list in this request. */
    public static function forget(): void
    {
        self::$cache = [];
    }

    /** @return array<int, array{usr_id: int, class_teacher: bool, group: string}> the own list */
    private function stored(): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[(int) $row['usr_id']] = $this->toTeacher($row);
        }
        return $all;
    }

    /** @return array{usr_id: int, class_teacher: bool, group: string}|null */
    public function get(int $usrId): ?array
    {
        return $this->all()[$usrId] ?? null;
    }

    /** Adds the person (as teacher) or changes her class teacher flag. */
    public function save(int $usrId, bool $classTeacher): void
    {
        $this->db->replace(self::TABLE, ['obj_id' => ['integer', $this->objId], 'usr_id' => ['integer', $usrId]], [
            'class_teacher' => ['integer', (int) $classTeacher],
            'updated' => ['integer', time()],
        ]);
        self::$cache = [];
    }

    public function delete(int $usrId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s AND usr_id = %s', ['integer', 'integer'], [$this->objId, $usrId]);
        self::$cache = [];
    }

    /** All teachers of the object (it is deleted). */
    public function deleteAll(): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
        self::$cache = [];
    }

    /** @return list<int> user ids of the class teachers */
    public function classTeachers(): array
    {
        return array_keys(array_filter($this->all(), static fn(array $t): bool => $t['class_teacher']));
    }

    private function toTeacher(array $row): array
    {
        return ['usr_id' => (int) $row['usr_id'], 'class_teacher' => (bool) ($row['class_teacher'] ?? false), 'group' => ''];
    }
}
