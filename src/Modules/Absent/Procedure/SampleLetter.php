<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\Stage;
use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * An invented example (never real student data) for the preview of a
 * step's letter in the administration.
 */
final class SampleLetter
{
    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @param array<string, FieldAssignment> $assignment
     * @param callable(string): string $textBlock
     * @return list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}>
     */
    public static function rows(Stage $stage, array $fields, array $assignment, callable $textBlock, string $sampleClass, string $sampleTeacher): array
    {
        $today = new \DateTimeImmutable('today');
        $minor = $stage->group === Stage::MINOR;
        $student = self::student($minor ? $today->modify('-15 years -2 months') : $today->modify('-19 years -2 months'));
        $letter = new ProcedureLetter(
            0,
            0,
            $stage->id,
            $stage->group,
            $stage->position,
            $stage->title,
            letterDate: $today->format('Y-m-d'),
            absences: $today->modify('-20 days')->format('d.m.Y') . ', ' . $today->modify('-14 days')->format('d.m.Y') . ' – ' . $today->modify('-12 days')->format('d.m.Y'),
            partial: $today->modify('-7 days')->format('d.m.Y'),
            salutation: $stage->fixedSalutation() ?? 'female'
        );
        $dates = [];
        for ($p = 1; $p < $stage->position; $p++) {
            $dates[$p] = $today->modify('-' . (21 * ($stage->position - $p)) . ' days');
        }
        return LetterValues::compute($fields, $assignment, $student, $sampleClass, $sampleTeacher, 'BL', $letter, $dates, $textBlock, []);
    }

    private static function student(\DateTimeImmutable $birth): Student
    {
        $row = [
            'last_name' => 'Beispiel', 'first_name' => 'Mia', 'birth_date' => $birth->format('d.m.Y'), 'salutation' => 'Frau',
            'street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt',
            'p1_last_name' => 'Beispiel', 'p1_first_name' => 'Eva', 'p1_street' => 'Musterweg 1', 'p1_postal_code' => '12345', 'p1_city' => 'Musterstadt',
            'p2_last_name' => 'Muster', 'p2_first_name' => 'Tom',
        ];
        return new Student(0, 'sample', $row, array_combine(array_keys($row), array_keys($row)));
    }
}
