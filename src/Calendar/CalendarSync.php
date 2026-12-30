<?php

declare(strict_types=1);

namespace SchoolAdministration\Calendar;

use SchoolAdministration\Config\PluginName;

/**
 * Keeps the ILIAS calendar of the persons in line with the dates of the
 * modules (user decision 2026-12-17): every person gets one personal
 * calendar "Schulias" (core calendar category of the user), the
 * appointments are core calendar entries and appear in the calendar, on
 * the dashboard ("Termine") and in the person's calendar subscription.
 * Done or deleted things are removed. Runs after every change in the
 * object and in the cron job.
 */
final class CalendarSync
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /** After a change in an object (at the end of the request). */
    public static function afterRequest(int $objId): void
    {
        static $registered = [];
        if ($objId <= 0 || isset($registered[$objId])) {
            return;
        }
        $registered[$objId] = true;
        \SchoolAdministration\Todo\TeacherWork::forget();
        register_shutdown_function(static function () use ($objId): void {
            try {
                global $DIC;
                (new self($DIC->database(), $DIC['component.factory']->getPlugin('xsa')))->syncObject($objId);
            } catch (\Throwable) {
                // the calendar never breaks a page; the cron job tries again
            }
        });
    }

    /** @return int number of changed appointments */
    /** @param bool $repair also bring back appointments deleted by hand (cron job) */
    public function syncObject(int $objId, bool $repair = false): int
    {
        $objLink = \ilLink::_getStaticLink(CalendarSources::refId($objId), 'xsa');
        // students' Klassengeschäfte lead to the main bar page, never into the object
        // (they may be in a role without access; user decision 2026-12-18)
        $mattersLink = self::todosLink();
        return $this->sync(
            $objId,
            (new CalendarSources($this->db, $this->plugin))->collect($objId),
            static fn(CalendarItem $i): string => str_starts_with($i->key, 'sbm:') ? $mattersLink : $objLink,
            $repair
        );
    }

    /** The to-dos for single persons: they belong to no object. @param list<CalendarItem> $wanted @return int number of changed appointments */
    public function syncTodos(array $wanted, bool $repair = false): int
    {
        $link = self::todosLink();
        return $this->sync(0, $wanted, static fn(CalendarItem $i): string => $link, $repair);
    }

    /** The page "To-dos" of the main bar */
    public static function todosLink(): string
    {
        return ILIAS_HTTP_PATH . '/ilias.php?baseClass=ilUIPluginRouterGUI&cmdClass=ilSchoolAdministrationTodoGUI&cmd=show';
    }

    /** @param list<CalendarItem> $wanted @param callable(CalendarItem): string $link */
    private function sync(int $objId, array $wanted, callable $link, bool $repair): int
    {
        $existing = [];
        $set = $this->db->queryF('SELECT usr_id, ckey, cal_id, hash FROM xsa_cal WHERE obj_id = %s', ['integer'], [$objId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $gone = $repair && !$this->exists((int) $row['cal_id']);
            // an appointment deleted by hand counts as changed: written again
            $existing[$row['usr_id'] . '|' . $row['ckey']] = ['cal_id' => (int) $row['cal_id'], 'hash' => $gone ? '' : (string) $row['hash']];
        }
        $diff = CalendarItem::diff($wanted, $existing);
        foreach ($diff['create'] as $item) {
            $calId = $this->write(null, $item, $link($item));
            if ($calId > 0) {
                $this->db->replace('xsa_cal', ['usr_id' => ['integer', $item->usrId], 'ckey' => ['text', $item->key]], [
                    'obj_id' => ['integer', $objId],
                    'cal_id' => ['integer', $calId],
                    'hash' => ['text', $item->hash()],
                ]);
            }
        }
        foreach ($diff['update'] as [$item, $calId]) {
            // an appointment deleted by hand is created again: keep its new id
            $newId = $this->write($calId, $item, $link($item));
            if ($newId > 0) {
                $this->db->update('xsa_cal', ['hash' => ['text', $item->hash()], 'cal_id' => ['integer', $newId]], ['usr_id' => ['integer', $item->usrId], 'ckey' => ['text', $item->key]]);
            }
        }
        foreach ($diff['delete'] as $id => $calId) {
            [$usrId, $key] = explode('|', $id, 2);
            $this->remove($calId);
            $this->db->manipulateF('DELETE FROM xsa_cal WHERE usr_id = %s AND ckey = %s', ['integer', 'text'], [(int) $usrId, $key]);
        }
        return count($diff['create']) + count($diff['update']) + count($diff['delete']);
    }

    /** The object is deleted: all its appointments go. */
    public function deleteObject(int $objId): void
    {
        $set = $this->db->queryF('SELECT cal_id FROM xsa_cal WHERE obj_id = %s', ['integer'], [$objId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $this->remove((int) $row['cal_id']);
        }
        $this->db->manipulateF('DELETE FROM xsa_cal WHERE obj_id = %s', ['integer'], [$objId]);
    }

    /** @return list<int> all School Administration objects (cron job) */
    public static function objects(\ilDBInterface $db): array
    {
        $set = $db->query('SELECT id FROM xsa_data');
        $ids = [];
        while ($row = $db->fetchAssoc($set)) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    private function write(?int $calId, CalendarItem $item, string $link): int
    {
        if ($calId !== null && $calId > 0 && !$this->exists($calId)) {
            $calId = null;
        }
        $entry = new \ilCalendarEntry($calId ?? 0);
        $entry->setTitle(mb_substr($item->title, 0, 128));
        $entry->setDescription(trim($item->description . "\n" . $link));
        $fullDay = $item->time === '';
        $entry->setFullday($fullDay);
        if ($fullDay) {
            $entry->setStart(new \ilDate($item->date, IL_CAL_DATE));
            $entry->setEnd(new \ilDate($item->date, IL_CAL_DATE));
        } else {
            $tz = \ilObjUser::_lookupPref($item->usrId, 'user_tz') ?: date_default_timezone_get();
            $start = new \ilDateTime($item->date . ' ' . $item->time . ':00', IL_CAL_DATETIME, (string) $tz);
            $entry->setStart($start);
            $end = clone $start;
            $end->increment(\ilDateTime::HOUR, 1);
            $entry->setEnd($end);
        }
        if ($calId !== null && $calId > 0) {
            $entry->update();
            return $calId;
        }
        $entry->save();
        $newId = $entry->getEntryId();
        $categoryId = $this->category($item->usrId);
        if ($newId > 0 && $categoryId > 0) {
            (new \ilCalendarCategoryAssignments($newId))->addAssignment($categoryId);
        }
        return $newId;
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

    /** The personal calendar of the plugin for the person, named like the plugin in her language (made once, made again if deleted). */
    private function category(int $usrId): int
    {
        $set = $this->db->queryF('SELECT cat_id FROM xsa_cal_cat WHERE usr_id = %s', ['integer'], [$usrId]);
        $row = $this->db->fetchAssoc($set);
        $catId = $row ? (int) $row['cat_id'] : 0;
        if ($catId > 0) {
            $check = $this->db->queryF('SELECT cat_id FROM cal_categories WHERE cat_id = %s AND obj_id = %s AND type = %s', ['integer', 'integer', 'integer'], [$catId, $usrId, \ilCalendarCategory::TYPE_USR]);
            if ($this->db->fetchAssoc($check)) {
                return $catId;
            }
        }
        $category = new \ilCalendarCategory(0);
        $category->setTitle(PluginName::get(\ilObjUser::_lookupLanguage($usrId)));
        $category->setColor('#2F6F8F');
        $category->setType(\ilCalendarCategory::TYPE_USR);
        $category->setObjId($usrId);
        $catId = $category->add();
        $this->db->replace('xsa_cal_cat', ['usr_id' => ['integer', $usrId]], ['cat_id' => ['integer', $catId]]);
        return $catId;
    }
}
