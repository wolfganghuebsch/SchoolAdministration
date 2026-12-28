<?php

declare(strict_types=1);

namespace SchoolAdministration\Events;

use SchoolAdministration\Config\Settings;

/**
 * Writes an appointment of tab "Termine" into the core calendars chosen
 * for it (user decision 2026-12-18): the calendar of a linked group/course
 * (needs "edit_event" there, like core) and the school calendar (the
 * calendar of a group or course or a public calendar, chosen in
 * Administration › General › Schulkalender; also needs "edit_event" there,
 * for a public calendar in Administration › Kalender). One core
 * appointment per calendar; a change or deletion follows in every one.
 * Demo objects write nothing.
 */
final class EventCalendar
{
    public const SCHOOL = 'school';
    /** School calendar: a group/course (ref id) … */
    public const SETTING = 'event_school_ref';
    /** … or a public calendar (cat id); only one of both is set. */
    public const SETTING_PUBLIC = 'event_school_cal';

    public function __construct(private readonly \ilDBInterface $db, private readonly EventRepository $repo)
    {
    }

    public static function groupTarget(int $refId): string
    {
        return 'ref:' . $refId;
    }

    /** Ref id of a target "ref:<id>", 0 for the school calendar. */
    public static function refOf(string $target): int
    {
        return str_starts_with($target, 'ref:') ? (int) substr($target, 4) : 0;
    }

    /** Ref id of the group/course chosen as school calendar, 0 if none (or a public calendar is chosen). */
    public static function schoolRef(): int
    {
        $settings = new Settings();
        return $settings->getInt(self::SETTING_PUBLIC) > 0 ? 0 : $settings->getInt(self::SETTING);
    }

    /** The public calendar chosen as school calendar, 0 if none (or deleted). */
    public static function schoolPublic(): int
    {
        global $DIC;
        $catId = (new Settings())->getInt(self::SETTING_PUBLIC);
        if ($catId <= 0) {
            return 0;
        }
        $db = $DIC->database();
        $set = $db->queryF('SELECT cat_id FROM cal_categories WHERE cat_id = %s AND type = %s', ['integer', 'integer'], [$catId, \ilCalendarCategory::TYPE_GLOBAL]);
        return $db->fetchAssoc($set) ? $catId : 0;
    }

    /** @return array<int, string> the public calendars of the installation: cat_id => title */
    public static function publicCalendars(): array
    {
        global $DIC;
        $db = $DIC->database();
        $set = $db->queryF('SELECT cat_id, title FROM cal_categories WHERE type = %s ORDER BY title', ['integer'], [\ilCalendarCategory::TYPE_GLOBAL]);
        $result = [];
        while ($row = $db->fetchAssoc($set)) {
            $result[(int) $row['cat_id']] = (string) $row['title'];
        }
        return $result;
    }

    /** Calendar of the school calendar (public calendar or group/course), 0 if none, gone or switched off. */
    public static function schoolCategory(): int
    {
        return (new Settings())->getInt(self::SETTING_PUBLIC) > 0 ? self::schoolPublic() : self::groupCategory(self::schoolRef());
    }

    /** Public calendar: the core right in Administration › Kalender; group/course: the right there. */
    public static function mayWriteSchool(int $userId): bool
    {
        global $DIC;
        if ((new Settings())->getInt(self::SETTING_PUBLIC) > 0) {
            return self::schoolPublic() > 0
                && $DIC->rbac()->system()->checkAccessOfUser($userId, 'edit_event', \ilCalendarSettings::_getInstance()->getCalendarSettingsId());
        }
        return self::mayWriteGroup($userId, self::schoolRef());
    }

    /** Calendar of a group/course, 0 if it is gone, in the trash or its calendar is switched off. */
    public static function groupCategory(int $refId): int
    {
        if ($refId <= 0 || !\ilObject::_exists($refId, true) || \ilObject::_isInTrash($refId)) {
            return 0;
        }
        $objId = \ilObject::_lookupObjId($refId);
        if (!\ilCalendarSettings::_getInstance()->lookupCalendarActivated($objId)) {
            return 0;
        }
        return \ilCalendarCategories::_lookupCategoryIdByObjId($objId);
    }

    public static function mayWriteGroup(int $userId, int $refId): bool
    {
        global $DIC;
        return self::groupCategory($refId) > 0 && $DIC->access()->checkAccessOfUser($userId, 'edit_event', '', $refId);
    }

    public static function mayWrite(int $userId, string $target): bool
    {
        return $target === self::SCHOOL ? self::mayWriteSchool($userId) : self::mayWriteGroup($userId, self::refOf($target));
    }

    /**
     * Brings the calendars of an appointment in line: removed from the
     * calendars no longer wanted, written (or updated) in the others.
     *
     * A calendar that is switched off or gone, or a school calendar moved
     * (Administration) into one the person may not write into: the old
     * appointment is removed, never left behind or moved without the right.
     *
     * @param list<string> $wanted
     */
    public function sync(Event $event, array $wanted, int $userId): void
    {
        $demo = \SchoolAdministration\Demo\Demo::isDemo($event->objId);
        $current = $this->repo->targets($event->id);
        foreach ($current as $target => $calId) {
            if (!in_array($target, $wanted, true)) {
                $this->remove($calId);
                $this->repo->removeTarget($event->id, $target);
            }
        }
        foreach ($wanted as $target) {
            $catId = $target === self::SCHOOL ? self::schoolCategory() : self::groupCategory(self::refOf($target));
            $old = $current[$target] ?? 0;
            if ($old > 0 && $catId > 0 && !self::mayWrite($userId, $target) && !in_array($catId, $this->categories($old), true)) {
                $catId = 0;
            }
            if ($demo || $catId <= 0) {
                $this->remove($old);
                $this->repo->setTarget($event->id, $target, 0);
                continue;
            }
            $this->repo->setTarget($event->id, $target, $this->write($old, $event, $catId));
        }
    }

    /** The appointment is deleted: out of every calendar. */
    public function deleteEvent(Event $event): void
    {
        foreach ($this->repo->targets($event->id) as $calId) {
            $this->remove($calId);
        }
        $this->repo->delete($event->id);
    }

    /** The object is deleted, emptied or in the trash. */
    public function deleteObject(int $objId, bool $keepSettings = false): void
    {
        foreach ($this->repo->byObject($objId) as $event) {
            foreach ($this->repo->targets($event->id) as $calId) {
                $this->remove($calId);
            }
        }
        $this->repo->deleteByObject($objId, $keepSettings);
    }

    private function write(int $calId, Event $event, int $catId): int
    {
        $exists = $calId > 0 && $this->exists($calId);
        $entry = new \ilCalendarEntry($exists ? $calId : 0);
        $entry->setTitle(mb_substr($event->title, 0, 128));
        // cal_entries.description holds 4000 characters
        $entry->setDescription(mb_substr($event->description, 0, 4000));
        $entry->setLocation(mb_substr($event->location, 0, 128));
        $entry->setFullday($event->fullday);
        $entry->setStart($event->startDate());
        $entry->setEnd($event->endDate());
        if ($exists) {
            $entry->update();
            // the school calendar may have been changed in the administration
            $assignments = new \ilCalendarCategoryAssignments($calId);
            if (!in_array($catId, array_map('intval', $assignments->getAssignments()), true)) {
                $assignments->deleteAssignments();
                $assignments->addAssignment($catId);
            }
            return $calId;
        }
        $entry->save();
        $newId = $entry->getEntryId();
        if ($newId > 0) {
            (new \ilCalendarCategoryAssignments($newId))->addAssignment($catId);
        }
        return $newId;
    }

    /** @return list<int> */
    private function categories(int $calId): array
    {
        return array_map('intval', (new \ilCalendarCategoryAssignments($calId))->getAssignments());
    }

    private function exists(int $calId): bool
    {
        $set = $this->db->queryF('SELECT cal_id FROM cal_entries WHERE cal_id = %s', ['integer'], [$calId]);
        return (bool) $this->db->fetchAssoc($set);
    }

    private function remove(int $calId): void
    {
        if ($calId > 0 && $this->exists($calId)) {
            (new \ilCalendarEntry($calId))->delete();
            \ilCalendarCategoryAssignments::_deleteByAppointmentId($calId);
        }
    }
}
