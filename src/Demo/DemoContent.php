<?php

declare(strict_types=1);

namespace SchoolAdministration\Demo;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\DemoFilling;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\School\ClassListImport;
use SchoolAdministration\School\ClassListRepository;
use SchoolAdministration\School\PollRepository;

/**
 * "Mit Demodaten füllen" / "Demodaten löschen" (Einstellungen › Demodaten,
 * user decision 2026-12-18). Only an EMPTY object can be filled (no
 * entries, students, teachers or polls), so demo data never mix with real
 * ones; deleting the demo data empties the object completely. A demo
 * object sends no mails, creates no accounts and writes no calendar
 * entries (see Demo).
 */
final class DemoContent
{
    /** Group name of an object filled without one. */
    public const CLASS_TITLE = 'DEMO1';

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilPlugin $plugin
    ) {
    }

    public function isEmpty(int $objId): bool
    {
        return (new EntryRepository($this->db))->getByObject($objId) === []
            && (new ClassListRepository($this->db, $objId))->classes() === []
            // the teachers of the ILIAS group are always there and no data of the object
            && array_filter((new TeacherRepository($this->db, $objId))->all(), static fn(array $t): bool => $t['group'] === '') === []
            && (new PollRepository($this->db))->byObject($objId) === []
            && (new \SchoolAdministration\Events\EventRepository($this->db))->byObject($objId) === [];
    }

    /** @return int number of module entries created */
    public function fill(\ilObjSchoolAdministration $obj, int $userId): int
    {
        $objId = (int) $obj->getId();
        // first, so nothing below sends a mail or writes the calendar
        Demo::set($this->db, $objId, true);
        if ($obj->getClassTitle() === '') {
            $obj->setClassTitle(self::CLASS_TITLE);
            $obj->update();
        }
        $this->students($objId, $obj->getClassTitle());
        (new TeacherRepository($this->db, $objId))->save($userId, true);
        (new \SchoolAdministration\School\ClassSubjects($this->db, $objId))->save(array_map(
            fn(string $s): string => $this->plugin->txt('demo_subject_' . $s),
            ['german', 'math', 'english', 'politics', 'sports']
        ));
        $this->poll($objId, $userId);
        $entries = new EntryRepository($this->db);
        $count = 0;
        foreach (ModuleRegistry::ids() as $id) {
            if (!ModuleRegistry::isEnabled($id)) {
                continue;
            }
            $module = ModuleRegistry::get($id, $this->plugin);
            $entry = $entries->create(
                $objId,
                $id,
                $this->plugin->txt('demo_title_' . $id),
                '',
                $module->hasDate() ? date('Y-m-d', strtotime('+21 days')) : null
            );
            if ($module instanceof ProtectedEntries) {
                $module->entryCreated($entry, $userId);
            }
            if ($module instanceof DemoFilling) {
                $module->fillDemo($entry, $userId);
            }
            $count++;
        }
        return $count;
    }

    /** Empties the object completely and makes it a normal object again. */
    public function clear(\ilObjSchoolAdministration $obj): void
    {
        $obj->deleteContent(true);
        Demo::set($this->db, (int) $obj->getId(), false);
        // the group name the demo set itself
        if ($obj->getClassTitle() === self::CLASS_TITLE) {
            $obj->setClassTitle('');
            $obj->update();
        }
    }

    private function students(int $objId, string $class): void
    {
        $rows = DemoStudents::rows($class, new \DateTimeImmutable('today'));
        $columns = ClassListImport::columns(DemoStudents::HEADER);
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[ClassListImport::keyOf($row, $columns)] = $row;
        }
        (new ClassListRepository($this->db, $objId))->apply($class, $keyed);
    }

    private function poll(int $objId, int $userId): void
    {
        $titles = array_values(array_filter(array_map('trim', explode('|', $this->plugin->txt('demo_poll_options')))));
        $options = array_map(static fn(int $i, string $t): array => ['id' => $i + 1, 'title' => $t], array_keys($titles), $titles);
        $polls = new PollRepository($this->db);
        $id = $polls->save(
            null,
            $objId,
            $this->plugin->txt('demo_poll_question'),
            $options,
            false,
            date('Y-m-d', strtotime('+7 days')),
            0,
            null,
            $userId,
            [$userId]
        );
        $polls->setSent($id);
    }
}
