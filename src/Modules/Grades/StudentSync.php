<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\School\ClassListImport;
use SchoolAdministration\School\ClassListRepository;

/**
 * The students of a grade query always follow Verwaltung › Klassenstammdaten
 * (user decision 2026-12-16): new ones appear at once, archived or missing
 * ones are hidden; their grades stay and come back with them. Runs before
 * every page of a query and before the reminder.
 */
final class StudentSync
{
    /** @var array<int, string> entry id => class title: once per request */
    private static array $done = [];

    /** @return string the class title of the object's class master data ('' if none) */
    public static function run(\ilDBInterface $db, int $objId, int $entryId): string
    {
        if (isset(self::$done[$entryId])) {
            return self::$done[$entryId];
        }
        $lists = new ClassListRepository($db, $objId);
        $class = $lists->ownClass();
        $students = [];
        if ($class !== null) {
            $profile = (new ExportProfileRepository($db))->get($class['profile_id']);
            foreach ($lists->students($class['id']) as $s) {
                if ($s['archived']) {
                    continue;
                }
                $columns = ClassListImport::columnsFor(array_keys($s['data']), $profile);
                $students[$s['key']] = [
                    'last_name' => ClassListImport::value($s['data'], $columns, ClassListImport::LAST_NAME),
                    'first_name' => ClassListImport::value($s['data'], $columns, ClassListImport::FIRST_NAME),
                ];
            }
        }
        (new QueryRepository($db))->syncStudents($entryId, $students);
        return self::$done[$entryId] = (string) ($class['title'] ?? '');
    }
}
