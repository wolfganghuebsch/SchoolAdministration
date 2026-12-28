<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * The students of an object (tab "Schüler*innen") as Student objects:
 * every field of the plugin (Formate der Klassenstammdaten, values added
 * by hand included) can be read with Student::get(). Archived ones
 * ("ausgeschieden") are left out, unless asked for.
 */
final class ClassData
{
    /** @var list<Student>|null */
    private ?array $students = null;

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** @return list<Student> the active students */
    public function students(): array
    {
        return $this->students ??= $this->load(false);
    }

    /**
     * Id of this person in the class list, 0 if she is not there. Modules
     * keep their own copy of a student with another id.
     */
    public function idOf(Student $student, bool $archivedToo = false): int
    {
        $list = $archivedToo ? $this->load(true) : $this->students();
        foreach ($list as $s) {
            if ($s->key === $student->key) {
                return $s->id;
            }
        }
        // columns assigned by hand can give another key: the same person, if there is only one
        $id = static fn(Student $s): string => mb_strtolower($s->lastName() . '|' . $s->firstName() . '|' . $s->get('birth_date'));
        $same = array_values(array_filter($list, static fn(Student $s): bool => $id($s) === $id($student)));
        return count($same) === 1 ? $same[0]->id : 0;
    }

    /** @return array<int, string> id => "First Last" of the wanted ones that are in the list, archived ones too */
    public function names(array $ids): array
    {
        $names = [];
        foreach ($this->load(true) as $s) {
            if (in_array($s->id, $ids, true)) {
                $names[$s->id] = trim($s->firstName() . ' ' . $s->lastName());
            }
        }
        return $names;
    }

    /** @return list<Student> */
    private function load(bool $archivedToo): array
    {
        $lists = new ClassListRepository($this->db, $this->objId);
        $class = $lists->ownClass();
        if ($class === null) {
            return [];
        }
        $rows = [];
        $header = [];
        foreach ($lists->students($class['id']) as $s) {
            if ($s['archived'] && !$archivedToo) {
                continue;
            }
            $rows[] = $s;
            foreach (array_keys($s['data']) as $column) {
                $header[(string) $column] = true;
            }
        }
        $header = array_keys($header);
        $profile = (new ExportProfileRepository($this->db))->get($class['profile_id']);
        $map = $profile !== null ? $profile->mapFor($header) : ImportProfile::map($header);
        return array_map(static fn(array $s): Student => new Student($s['id'], $s['key'], $s['data'], $map), $rows);
    }
}
