<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * Changes by hand in the single views of the tabs Schüler*innen, Eltern
 * and Betriebe: every changed value is saved in the student record and
 * logged for "Fürs Sekretariat" (ChangeLog).
 */
final class RecordEditor
{
    private ClassListRepository $repo;
    /** @var array{id: int, title: string, updated: int, profile_id: int}|null|false */
    private array|null|false $class = false;
    /** @var array<string, string|null>|null */
    private ?array $map = null;
    /** @var array<int, Student>|null all students (archived too) by id */
    private ?array $all = null;
    /** @var array<int, bool> */
    private array $archived = [];

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId, private readonly int $userId)
    {
        $this->repo = new ClassListRepository($db, $objId);
    }

    public function log(): ChangeLog
    {
        return new ChangeLog($this->db, $this->objId);
    }

    /** @return array{id: int, title: string, updated: int, profile_id: int}|null */
    public function ownClass(): ?array
    {
        if ($this->class === false) {
            $this->class = $this->repo->ownClass();
        }
        return $this->class;
    }

    /** @return array<string, string|null> field => column of the stored records */
    public function map(): array
    {
        $this->load();
        return $this->map ?? [];
    }

    /** @return list<Student> the active students, sorted by name */
    public function students(): array
    {
        $this->load();
        return array_values(array_filter($this->all ?? [], fn(Student $s): bool => !($this->archived[$s->id] ?? false)));
    }

    /** @return list<Student> the archived students, sorted by name */
    public function archivedStudents(): array
    {
        $this->load();
        return array_values(array_filter($this->all ?? [], fn(Student $s): bool => $this->archived[$s->id] ?? false));
    }

    /** A student of this object (archived too), null if unknown. */
    public function student(int $id): ?Student
    {
        $this->load();
        return $this->all[$id] ?? null;
    }

    public function isArchived(int $id): bool
    {
        $this->load();
        return $this->archived[$id] ?? false;
    }

    /**
     * Saves the changed items of one student and logs each change.
     *
     * @param array<string, string> $values item => new value
     * @return int number of changed values
     */
    public function save(Student $student, array $values): int
    {
        $class = $this->ownClass();
        if ($class === null) {
            return 0;
        }
        $map = $this->map();
        $data = $student->row;
        $changed = 0;
        $log = $this->log();
        foreach ($values as $item => $value) {
            $old = Record::value($data, $map, (string) $item);
            $value = trim($value);
            if ($old === $value) {
                continue;
            }
            $data = Record::set($data, $map, (string) $item, $value);
            $log->record($student->id, (string) $item, $old, $value, $this->userId);
            $changed++;
        }
        if ($changed > 0) {
            $this->repo->saveData($class['id'], $student->id, $data);
            $this->all = null;
            $this->map = null;
        }
        return $changed;
    }

    private function load(): void
    {
        if ($this->all !== null) {
            return;
        }
        $this->all = [];
        $this->archived = [];
        $class = $this->ownClass();
        if ($class === null) {
            $this->map = [];
            return;
        }
        $rows = $this->repo->students($class['id']);
        $header = [];
        foreach ($rows as $s) {
            foreach (array_keys($s['data']) as $column) {
                $header[(string) $column] = true;
            }
        }
        $header = array_keys($header);
        $profile = (new ExportProfileRepository($this->db))->get($class['profile_id']);
        // a field without a column is stored as a value added by hand (Record::column)
        $map = $profile !== null ? $profile->mapFor($header) : ImportProfile::map($header);
        $this->map = $map;
        usort($rows, static fn(array $a, array $b): int => strnatcasecmp(self::sortName($a['data'], $map), self::sortName($b['data'], $map)));
        foreach ($rows as $s) {
            $this->all[$s['id']] = new Student($s['id'], $s['key'], $s['data'], $this->map);
            $this->archived[$s['id']] = $s['archived'];
        }
    }

    /** @param array<string, string|null> $map */
    private static function sortName(array $data, array $map): string
    {
        return mb_strtolower(Record::value($data, $map, 'last_name') . ' ' . Record::value($data, $map, 'first_name'));
    }
}
