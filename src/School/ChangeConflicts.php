<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\ImportProfile;

/**
 * A new list against the open changes by hand (user decision 2026-12-17):
 * the file counts, but where it brings ANOTHER value for an item with an
 * open change, the user chooses which value applies; where it brings the
 * new value, the change counts as taken over. A field the file has no
 * column for keeps the value added by hand anyway.
 */
final class ChangeConflicts
{
    /**
     * @param array<string, array<string, string>>                     $rows    student key => data of the file
     * @param array<string, int>                                        $known   student key => student id
     * @param array<int, array<string, array{old: string, new: string}>> $open    student id => item => open net change
     * @param array<string, string|null>                                $fileMap field => column of the file
     * @return array{confirmed: list<array{student: int, item: string}>, conflicts: list<array{student: int, key: string, item: string, column: string, old: string, file: string, hand: string}>}
     */
    public static function find(array $rows, array $known, array $open, array $fileMap): array
    {
        $confirmed = [];
        $conflicts = [];
        foreach ($rows as $key => $data) {
            $student = $known[(string) $key] ?? 0;
            if ($student === 0 || !isset($open[$student])) {
                continue;
            }
            foreach ($open[$student] as $item => $change) {
                $column = Record::column($fileMap, (string) $item);
                if (str_starts_with($column, ImportProfile::MANUAL) || !array_key_exists($column, $data)) {
                    continue;
                }
                $file = Record::shown((string) $item, trim((string) $data[$column]));
                if ($file === Record::shown((string) $item, trim($change['new']))) {
                    $confirmed[] = ['student' => $student, 'item' => (string) $item];
                    continue;
                }
                $conflicts[] = [
                    'student' => $student,
                    'key' => (string) $key,
                    'item' => (string) $item,
                    'column' => $column,
                    'old' => $change['old'],
                    'file' => $file,
                    'hand' => $change['new'],
                ];
            }
        }
        return ['confirmed' => $confirmed, 'conflicts' => $conflicts];
    }
}
