<?php

declare(strict_types=1);

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;

/**
 * Data object of a School Administration hub in the repository. The hub
 * itself only has title, description and online; the content are its
 * module entries (table xsa_entry).
 */
class ilObjSchoolAdministration extends ilObjectPlugin
{
    private bool $online = false;
    /** The class of this object, e.g. "10a" (one object = one class). */
    private string $classTitle = '';
    /** Its education programme ("Bildungsgang", xsa_abs_school_form), 0: none. */
    private int $schoolFormId = 0;

    public function __construct(int $a_ref_id = 0)
    {
        parent::__construct($a_ref_id);
    }

    protected function initType(): void
    {
        $this->setType(ilSchoolAdministrationPlugin::ID);
    }

    protected function doCreate(bool $clone_mode = false): void
    {
        $this->db->insert('xsa_data', [
            'id' => ['integer', $this->getId()],
            'is_online' => ['integer', (int) $this->online],
            'class_title' => ['text', mb_substr($this->classTitle, 0, 100)],
            'school_form_id' => ['integer', $this->schoolFormId],
        ]);
    }

    protected function doRead(): void
    {
        $set = $this->db->queryF('SELECT is_online, class_title, school_form_id FROM xsa_data WHERE id = %s', ['integer'], [$this->getId()]);
        if ($row = $this->db->fetchAssoc($set)) {
            $this->online = (bool) $row['is_online'];
            $this->classTitle = (string) ($row['class_title'] ?? '');
            $this->schoolFormId = (int) ($row['school_form_id'] ?? 0);
        }
    }

    protected function doUpdate(): void
    {
        $this->db->update(
            'xsa_data',
            [
                'is_online' => ['integer', (int) $this->online],
                'class_title' => ['text', mb_substr($this->classTitle, 0, 100)],
                'school_form_id' => ['integer', $this->schoolFormId],
            ],
            ['id' => ['integer', $this->getId()]]
        );
    }

    /** Deleting the hub deletes all its entries with their data (usually already done when it went to the trash). */
    protected function doDelete(): void
    {
        global $DIC;
        (new \SchoolAdministration\Hub\TrashPurge($DIC, $this->getPlugin()))->purge($this->getId(), [$this->getRefId()]);
        $this->deleteContent();
        $this->db->manipulateF('DELETE FROM xsa_data WHERE id = %s', ['integer'], [$this->getId()]);
    }

    /**
     * Everything in the object: entries with their data, teachers, student
     * lists with their log, polls, account links and calendar entries.
     * Used when it is deleted and by "Demodaten löschen" ($keepSettings:
     * the groups linked in Termine › Einstellungen stay).
     */
    public function deleteContent(bool $keepSettings = false): void
    {
        global $DIC;
        $this->entryService()->deleteAll($this->getId(), false);
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses($this->db))->deleteObject($this->getId());
        (new \SchoolAdministration\Config\TeacherRepository($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\FiledLetters($this->db, $DIC->resourceStorage(), $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\ClassListRepository($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\ChangeLog($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\GapIgnores($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\PollRepository($this->db))->deleteByObject($this->getId());
        (new \SchoolAdministration\School\AccountLinks($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\Calendar\CalendarSync($this->db, $this->getPlugin()))->deleteObject($this->getId());
        (new \SchoolAdministration\Events\EventCalendar($this->db, new \SchoolAdministration\Events\EventRepository($this->db)))->deleteObject($this->getId(), $keepSettings);
        (new \SchoolAdministration\School\ClassOffices($this->db, $this->getId()))->deleteAll();
        (new \SchoolAdministration\School\ClassSubjects($this->db, $this->getId()))->save([]);
        (new \SchoolAdministration\School\SummaryRepository($this->db, $this->getId()))->deleteAll();
    }

    /** Copying the hub copies all its entries (settings, teams, templates, class groups; no data sources). */
    protected function doCloneObject(ilObject2 $new_obj, int $a_target_id, ?int $a_copy_id = null): void
    {
        /** @var ilObjSchoolAdministration $new_obj */
        $new_obj->setOnline(false);
        $new_obj->setClassTitle($this->classTitle);
        $new_obj->setSchoolFormId($this->schoolFormId);
        $new_obj->update();
        (new \SchoolAdministration\School\ClassSubjects($this->db, (int) $new_obj->getId()))
            ->save((new \SchoolAdministration\School\ClassSubjects($this->db, (int) $this->getId()))->all());
        // a copy of a demo object is a demo object too (user decision 2026-12-18)
        if (\SchoolAdministration\Demo\Demo::isDemo((int) $this->getId())) {
            \SchoolAdministration\Demo\Demo::set($this->db, (int) $new_obj->getId(), true);
        }
        $this->entryService()->copyAll($this->getId(), $new_obj->getId());
    }

    /** The field as entered, '' if the title applies; to show the class use lookupClassTitle(). */
    public function getClassTitle(): string
    {
        return $this->classTitle;
    }

    public function setClassTitle(string $classTitle): void
    {
        $this->classTitle = trim($classTitle);
    }

    public function getSchoolFormId(): int
    {
        return $this->schoolFormId;
    }

    public function setSchoolFormId(int $id): void
    {
        $this->schoolFormId = max(0, $id);
    }

    /** The education programme of an object without loading it (0: none or deleted). */
    public static function lookupSchoolFormId(int $objId): int
    {
        global $DIC;
        $set = $DIC->database()->queryF('SELECT school_form_id FROM xsa_data WHERE id = %s', ['integer'], [$objId]);
        $row = $DIC->database()->fetchAssoc($set);
        $id = $row ? (int) ($row['school_form_id'] ?? 0) : 0;
        return $id > 0 && (new \SchoolAdministration\Modules\Absent\Data\SchoolFormRepository($DIC->database()))->title($id) !== null ? $id : 0;
    }

    /**
     * The class of an object without loading it: the field "Gruppe (Klasse)",
     * if it is empty the title of the object (user decision 2026-12-26).
     */
    public static function lookupClassTitle(int $objId): string
    {
        $own = self::lookupOwnClassTitle($objId);
        return $own !== '' ? $own : mb_substr(trim(ilObject::_lookupTitle($objId)), 0, 100);
    }

    /** Only the field "Gruppe (Klasse)" as entered ('' if the title applies). */
    public static function lookupOwnClassTitle(int $objId): string
    {
        global $DIC;
        $set = $DIC->database()->queryF('SELECT class_title FROM xsa_data WHERE id = %s', ['integer'], [$objId]);
        $row = $DIC->database()->fetchAssoc($set);
        return $row ? trim((string) ($row['class_title'] ?? '')) : '';
    }

    public function isOnline(): bool
    {
        return $this->online;
    }

    public function setOnline(bool $online): void
    {
        $this->online = $online;
    }

    private function entryService(): EntryService
    {
        return new EntryService($this->getPlugin(), new EntryRepository($this->db));
    }
}
