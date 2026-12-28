<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Plan of an upload against the students already known: new and known
 * (same key, their data is updated). Students missing in the file are
 * never removed or marked. Rows without name are skipped; a key twice in
 * the file: the last row wins.
 */
final class StudentImport
{
    /**
     * @param list<string>               $known keys of the students already stored
     * @param list<array<string, string>> $rows  column => value
     * @param array<string, string|null> $map   field => column
     */
    public function __construct(array $known, array $rows, array $map)
    {
        $byKey = [];
        foreach ($rows as $row) {
            $student = new Student(0, '', $row, $map);
            if ($student->lastName() === '' && $student->firstName() === '') {
                $this->skipped++;
                continue;
            }
            $byKey[Student::keyOf($row, $map)] = $row;
        }
        $this->rows = $byKey;
        $this->new = array_values(array_diff(array_keys($byKey), $known));
        $this->updated = array_values(array_intersect(array_keys($byKey), $known));
        foreach ($byKey as $row) {
            if ((new Student(0, '', $row, $map))->birthDate() === null) {
                $this->noBirthDate++;
            }
        }
    }

    /** @var array<string, array<string, string>> key => row */
    public readonly array $rows;
    /** @var list<string> */
    public readonly array $new;
    /** @var list<string> */
    public readonly array $updated;
    public int $skipped = 0;
    public int $noBirthDate = 0;
}
