<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\School\ClassData;

/**
 * Days missed without excuse from the class book, as a proposal for the
 * days of a new absence letter: whole days of the running school year that
 * no letter to this student names yet. Nothing is written by itself; the
 * teacher sees the days in the form and can change them.
 */
final class ClassBookDays
{
    /**
     * @param list<string> $unexcused Y-m-d, oldest first
     * @param list<string> $open still without a reason, only as a hint
     */
    private function __construct(public readonly array $unexcused, public readonly array $open)
    {
    }

    public static function forStudent(\ilDBInterface $db, int $objId, int $entryId, Student $student): self
    {
        if (!ModuleRegistry::isEnabled(ClassBookModule::ID)) {
            return new self([], []);
        }
        $id = (new ClassData($db, $objId))->idOf($student);
        $marks = [];
        $repo = new BookRepository($db);
        [$from, $to] = [self::yearStart(date('Y-m-d')), date('Y-m-d')];
        foreach ($id === 0 ? [] : (new EntryRepository($db))->getByObject($objId) as $entry) {
            if ($entry->module === ClassBookModule::ID) {
                array_push($marks, ...(Statistics::ofStudents($repo->marks($entry->id, $from, $to), $repo->closed($entry->id, $from, $to))[$id] ?? []));
            }
        }
        if ($marks === []) {
            return new self([], []);
        }
        $letters = [];
        $procedures = new ProcedureRepository($db);
        foreach ($procedures->byClass($entryId) as $case) {
            if ($case->studentId === $student->id) {
                foreach ($procedures->letters($case) as $l) {
                    if ($l->isLetter() && $l->status !== ProcedureLetter::CANCELLED) {
                        $letters[] = new AbsenceDays($l->absences, $l->letterDay());
                    }
                }
            }
        }
        $dates = Statistics::dates($marks);
        return new self(self::without($dates[Marks::UNEXCUSED], $letters), self::without($dates[Marks::OPEN], $letters));
    }

    /** First of August. */
    public static function yearStart(string $day): string
    {
        $year = (int) substr($day, 0, 4);
        return (substr($day, 5, 2) >= '08' ? $year : $year - 1) . '-08-01';
    }

    /**
     * The days no letter names yet.
     *
     * @param list<string> $days Y-m-d
     * @param list<AbsenceDays> $letters
     * @return list<string>
     */
    public static function without(array $days, array $letters): array
    {
        return array_values(array_filter($days, static function (string $day) use ($letters): bool {
            foreach ($letters as $l) {
                foreach ($l->ranges as [$from, $to]) {
                    if ($day >= $from->format('Y-m-d') && $day <= $to->format('Y-m-d')) {
                        return false;
                    }
                }
            }
            return true;
        }));
    }

    /** "03.11.2026, 04.11.2026", as typed in a letter. @param list<string> $days */
    public static function text(array $days): string
    {
        return implode(', ', array_map(static fn(string $d): string => (new \DateTimeImmutable($d))->format('d.m.Y'), $days));
    }
}
