<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent;

use SchoolAdministration\Modules\Absent\Data\ClassRepository;
use SchoolAdministration\Modules\Absent\Data\ExportProfile;
use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\SchoolClass;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\StudentImport;
use SchoolAdministration\Modules\Absent\Data\StudentRepository;
use SchoolAdministration\School\ClassListRepository;

/**
 * Takes the students of an Absentismus class from Schüler*innen (the class
 * master data of the object, user decision 2026-12-16): new ones are added,
 * known ones updated (only real changes are written), nobody is removed;
 * archived ones are not offered. Once per request.
 */
final class StudentSync
{
    /** @var array<int, bool> entry ids synced in this request */
    private static array $synced = [];

    public static function run(\ilDBInterface $db, int $objId, int $entryId, int $userId): void
    {
        if (isset(self::$synced[$entryId])) {
            return;
        }
        self::$synced[$entryId] = true;
        $lists = new ClassListRepository($db, $objId);
        $own = $lists->ownClass();
        if ($own === null) {
            return;
        }
        $header = [];
        $rows = [];
        foreach ($lists->students($own['id']) as $student) {
            if ($student['archived']) {
                continue;
            }
            foreach (array_keys($student['data']) as $column) {
                if (!in_array((string) $column, $header, true)) {
                    $header[] = (string) $column;
                }
            }
            $rows[] = $student['data'];
        }
        if ($rows === []) {
            return;
        }
        $classes = new ClassRepository($db);
        $students = new StudentRepository($db);
        $class = self::schoolClass($db, $objId, $entryId, $userId);
        if ($class->header !== $header) {
            $class->header = $header;
            $classes->save($class);
        }
        $import = new StudentImport($students->keys($entryId), $rows, self::columnMap($db, $objId, $entryId, $class));
        $result = $students->apply($entryId, $import);
        if ($result['new'] > 0 || $result['changed'] > 0) {
            $classes->touch($entryId);
        }
    }

    /** The class; the education programme of the object (Settings) wins (one object = one class). */
    public static function schoolClass(\ilDBInterface $db, int $objId, int $entryId, int $userId): SchoolClass
    {
        $class = (new ClassRepository($db))->getOrCreate($entryId, $userId);
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($objId);
        if ($track > 0) {
            $class->formId = $track;
        }
        return $class;
    }

    /**
     * Field => column for the last upload: the export template of the class's
     * school form plus the columns chosen by hand for this class; without
     * an export template the suggestion from the usual column names.
     *
     * @return array<string, string|null>
     */
    public static function columnMap(\ilDBInterface $db, int $objId, int $entryId, SchoolClass $class, bool $withOwn = true): array
    {
        $own = $withOwn ? (new ClassRepository($db))->columnMap($entryId) : [];
        $profile = self::profile($db, $objId, $class);
        return $profile !== null ? $profile->mapFor($class->header, $own) : ImportProfile::map($class->header, $own);
    }

    /** The format the class master data were read with, else the one of the school form. */
    public static function profile(\ilDBInterface $db, int $objId, SchoolClass $class): ?ExportProfile
    {
        $own = (new ClassListRepository($db, $objId))->ownClass();
        $profiles = new ExportProfileRepository($db);
        $id = (int) ($own['profile_id'] ?? 0);
        if ($id === 0 || $profiles->get($id) === null) {
            $id = $class->formId > 0 ? (new SchoolFormRepository($db))->profileId($class->formId) : 0;
        }
        return $profiles->get($id);
    }
}
