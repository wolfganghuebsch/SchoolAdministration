<?php

declare(strict_types=1);

namespace SchoolAdministration\Calendar;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradesModule;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\PollMailer;
use SchoolAdministration\School\PollRepository;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;

/**
 * Every date of the modules of one object as appointments of the persons
 * concerned (user decision 2026-12-17). Something done disappears
 * (ticked, voted, all grades entered, resubmission done). Never a
 * student's name: Absentismus appointments name only the class.
 *
 * - Klassengeschäfte: "Abgeben bis" for students not ticked (confirmed account)
 * - Notenabfrage: "Noten eintragen bis" for invited teachers with grades missing
 * - Umfragen: "Abstimmen bis" for asked teachers who have not voted
 * - Sprechtag: the day for the teachers of the Kollegium
 * - Gefährdung der Versetzung: the conference for the class teachers
 * - Absentismus: resubmission and planned talks for the class teachers
 */
final class CalendarSources
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /**
     * @param bool $forCalendar false: also for demo data (list "Jetzt zu tun" of tab "Übersicht")
     * @return list<CalendarItem>
     */
    public function collect(int $objId, bool $forCalendar = true): array
    {
        $refId = self::refId($objId);
        // demo data never go into a calendar
        if ($refId === 0 || ($forCalendar && \SchoolAdministration\Demo\Demo::isDemo($objId))) {
            return [];
        }
        $class = \ilObjSchoolAdministration::lookupClassTitle($objId);
        $items = [];
        foreach ((new EntryRepository($this->db))->getByObject($objId) as $entry) {
            if (!$entry->online || !ModuleRegistry::isEnabled($entry->module)) {
                continue;
            }
            try {
                array_push($items, ...match ($entry->module) {
                    SubmissionsModule::ID => $this->submissions($entry),
                    GradesModule::ID => $this->grades($entry, $class),
                    TrainerConsultationDayModule::ID => $this->trainerDay($entry, $objId, $refId),
                    PromoRiskModule::ID => $this->conference($entry, $objId, $class),
                    AbsentModule::ID => $this->absent($entry, $objId, $class),
                    default => [],
                });
            } catch (\Throwable) {
                // one module with a problem never stops the others
            }
        }
        array_push($items, ...$this->polls($objId, $refId, $forCalendar));
        array_push($items, ...$this->otherDays($objId, $refId));
        return $items;
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** @return list<CalendarItem> */
    private function submissions(Entry $entry): array
    {
        $s = (new SubmissionRepository($this->db))->get($entry->id);
        if ($s === null || $s->sent === 0 || $s->deadline === null) {
            return [];
        }
        $repo = new SubmissionRepository($this->db);
        $columns = $repo->columns($entry->id);
        $ticks = $repo->ticks($entry->id);
        $texts = $repo->notes($entry->id);
        $links = (new AccountLinks($this->db, $entry->objId))->confirmed();
        $items = [];
        foreach ((new RecordEditor($this->db, $entry->objId, 0))->students() as $st) {
            if (isset($links[$st->id]) && \SchoolAdministration\Modules\Submissions\Data\Column::missing($columns, $ticks, $texts, $st->id) !== []) {
                $items[] = new CalendarItem($links[$st->id], 'sbm:' . $entry->id, sprintf($this->txt('cal_sbm'), $entry->title), $s->deadline, '', '', $entry->id);
            }
        }
        return $items;
    }

    /** @return list<CalendarItem> */
    private function grades(Entry $entry, string $class): array
    {
        $repo = new QueryRepository($this->db);
        $query = $repo->get($entry->id);
        if ($query === null || $query->deadline === null) {
            return [];
        }
        $invited = $repo->invited($entry->id);
        $items = [];
        foreach (array_keys($repo->missingByMember($query)) as $usrId) {
            if (($invited[$usrId] ?? 0) > 0) {
                $items[] = new CalendarItem((int) $usrId, 'grd:' . $entry->id, sprintf($this->txt('cal_grd'), $entry->title, $class), (string) $query->deadline, '', '', $entry->id);
            }
        }
        return $items;
    }

    /** @return list<CalendarItem> */
    private function polls(int $objId, int $refId, bool $forCalendar = true): array
    {
        $today = date('Y-m-d');
        $repo = new PollRepository($this->db);
        $kollegium = PollMailer::voters($this->db, $objId, $refId);
        $items = [];
        foreach ($repo->byObject($objId) as $poll) {
            // "Jetzt zu tun" only while one can still vote
            if ($poll->sent === 0 || $poll->deadline === null || (!$forCalendar && !$poll->isOpen($today))) {
                continue;
            }
            $answers = $repo->answers($poll->id);
            foreach (PollMailer::open($poll->participants($kollegium), $answers) as $usrId) {
                $items[] = new CalendarItem($usrId, 'poll:' . $poll->id, sprintf($this->txt('cal_poll'), mb_strimwidth($poll->question, 0, 80, '…')), $poll->deadline);
            }
        }
        return $items;
    }

    /** @return list<CalendarItem> */
    private function trainerDay(Entry $entry, int $objId, int $refId): array
    {
        if ($entry->eventDate === null || $entry->eventDate === '') {
            return [];
        }
        $date = substr($entry->eventDate, 0, 10);
        $teachers = PollMailer::voters($this->db, $objId, $refId);
        if ($teachers === []) {
            $teachers = [(int) \ilObject::_lookupOwner($objId)];
        }
        return array_map(fn(int $usrId): CalendarItem => new CalendarItem($usrId, 'tcd:' . $entry->id, sprintf($this->txt('cal_tcd'), $entry->title), $date, '', '', $entry->id), $teachers);
    }

    /**
     * Consultation days of other classes this class agreed to: its teachers,
     * except those who have the day from another class already.
     *
     * @return list<CalendarItem>
     */
    private function otherDays(int $objId, int $refId): array
    {
        if (!ModuleRegistry::isEnabled(TrainerConsultationDayModule::ID)) {
            return [];
        }
        $items = [];
        $classes = new DayClasses($this->db);
        foreach ($classes->daysOf($objId) as $day) {
            $entry = $day['entry'];
            if ($day['state'] !== DayClasses::ACCEPTED) {
                continue;
            }
            $covered = array_map(static fn(CalendarItem $i): int => $i->usrId, $this->trainerDay($entry, $entry->objId, self::refId($entry->objId)));
            foreach ($classes->accepted($entry->id) as $other) {
                if ($other < $objId) {
                    array_push($covered, ...PollMailer::voters($this->db, $other, self::refId($other)));
                }
            }
            foreach ($this->trainerDay($entry, $objId, $refId) as $item) {
                if (!in_array($item->usrId, $covered, true)) {
                    $items[] = $item;
                }
            }
        }
        return $items;
    }

    /** @return list<CalendarItem> */
    private function conference(Entry $entry, int $objId, string $class): array
    {
        $pr = (new PrRepository($this->db))->get($entry->id);
        if ($pr === null || $pr->conferenceDate === null || $pr->conferenceDate === '') {
            return [];
        }
        $date = substr($pr->conferenceDate, 0, 10);
        return array_map(fn(int $usrId): CalendarItem => new CalendarItem($usrId, 'pr:' . $entry->id, sprintf($this->txt('cal_pr'), $class), $date, '', '', $entry->id), $this->classTeachers($objId));
    }

    /** @return list<CalendarItem> */
    private function absent(Entry $entry, int $objId, string $class): array
    {
        $repo = new ProcedureRepository($this->db);
        $teachers = $this->classTeachers($objId);
        $today = date('Y-m-d');
        $items = [];
        foreach ($repo->running($entry->id) as $p) {
            $resubmit = $p->resubmitDay();
            if ($resubmit !== null) {
                foreach ($teachers as $usrId) {
                    $items[] = new CalendarItem($usrId, 'absr:' . $p->id, sprintf($this->txt('cal_abs_resubmit'), $class), $resubmit->format('Y-m-d'), '', '', $entry->id);
                }
            }
            foreach ($repo->letters($p) as $step) {
                if ($step->kind !== 'talk' || $step->letterDate === '' || $step->letterDay()->format('Y-m-d') < $today) {
                    continue;
                }
                foreach ($teachers as $usrId) {
                    $items[] = new CalendarItem($usrId, 'abst:' . $step->id, sprintf($this->txt('cal_abs_talk'), $class), $step->letterDay()->format('Y-m-d'), $step->time, '', $entry->id);
                }
            }
        }
        return $items;
    }

    /** @return list<int> class teachers of the Kollegium, else the creator of the object */
    private function classTeachers(int $objId): array
    {
        $teachers = Staff::classTeachers($objId);
        return $teachers !== [] ? $teachers : [(int) \ilObject::_lookupOwner($objId)];
    }

    public static function refId(int $objId): int
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return (int) $refId;
            }
        }
        return 0;
    }
}
