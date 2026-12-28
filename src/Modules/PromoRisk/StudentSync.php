<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk;

use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\School\ClassListImport;
use SchoolAdministration\School\ClassListRepository;

/**
 * The students of a conference always follow Verwaltung › Klassenstammdaten
 * (like the Notenabfrage): new ones appear, archived or missing ones are
 * hidden, their levels stay. Once per request.
 */
final class StudentSync
{
    /** @var array<int, bool> */
    private static array $done = [];

    public static function run(\ilDBInterface $db, int $objId, int $entryId): void
    {
        if (isset(self::$done[$entryId])) {
            return;
        }
        self::$done[$entryId] = true;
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
        (new PrRepository($db))->syncStudents($entryId, $students);
    }
}
