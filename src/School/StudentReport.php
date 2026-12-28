<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Procedure\AbsenceDays;
use SchoolAdministration\Modules\Absent\Procedure\Procedure;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureLetter;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Patterns;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradesModule;
use SchoolAdministration\Modules\PromoRisk\Data\LevelRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\Data\RiskCalc;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\Modules\Submissions\Data\Column;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;

/**
 * What all modules of the object know about one student (user message
 * 2026-12-27, "dass man sich ein bild über einen schüler machen kann, also
 * aus allen modulen daten gesammelt werden für einen bericht"), only for
 * class teachers ("bericht: nur klassenlehrer erstmal"). Always read anew,
 * never stored; every module still says itself who may see its entries.
 */
final class StudentReport
{
    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilSchoolAdministrationPlugin $plugin,
        private readonly \ILIAS\ResourceStorage\Services $irss,
        private readonly int $objId,
        private readonly int $userId
    ) {
    }

    /** Class teachers only, not the school management (user message 2026-12-27). */
    public static function mayRead(int $objId, int $userId): bool
    {
        return Staff::isClassTeacher($objId, $userId);
    }

    /** @return list<array{title: string, rows: list<array{0: string, 1: string}>}> only sections with something in them, plain text */
    public function sections(Student $s): array
    {
        $entries = array_reverse((new EntryRepository($this->db))->getByObject($this->objId));
        $sections = [['title' => $this->txt('rep_person'), 'rows' => $this->person($s)]];
        $builders = [
            ClassBookModule::ID => fn(Entry $e): array => $this->classBook($e, $s),
            AbsentModule::ID => fn(Entry $e): array => $this->procedures($e, $s),
            GradesModule::ID => fn(Entry $e): array => $this->grades($e, $s),
            PromoRiskModule::ID => fn(Entry $e): array => $this->promoRisk($e, $s),
        ];
        foreach ($builders as $id => $build) {
            foreach ($this->entries($entries, $id) as $entry) {
                try {
                    $rows = $build($entry);
                } catch (\Throwable $e) {
                    // said instead of left out: a report must not look complete when it is not
                    \ilLoggerFactory::getRootLogger()->error('xsa report ' . $id . ': ' . $e->getMessage());
                    $rows = [['', $this->txt('rep_failed')]];
                }
                $sections[] = ['title' => $entry->title, 'rows' => $rows];
            }
        }
        $sections[] = ['title' => $this->txt('sum_auto_submissions'), 'rows' => $this->submissions($this->entries($entries, SubmissionsModule::ID), $s)];
        $sections[] = ['title' => $this->txt('ltr_filed'), 'rows' => $this->filed($s)];
        $sections[] = ['title' => $this->txt('rep_notes'), 'rows' => $this->ownColumns($s)];
        return array_values(array_filter($sections, static fn(array $sec): bool => $sec['rows'] !== []));
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /**
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    private function entries(array $entries, string $module): array
    {
        if (!ModuleRegistry::isEnabled($module)) {
            return [];
        }
        $m = ModuleRegistry::get($module, $this->plugin);
        return array_values(array_filter($entries, fn(Entry $e): bool => $e->module === $module && (!$m instanceof ProtectedEntries || $m->mayAccess($e, $this->userId))));
    }

    /**
     * Only rows with a value.
     *
     * @param list<array{0: string, 1: string}> $rows
     * @return list<array{0: string, 1: string}>
     */
    private static function filled(array $rows): array
    {
        return array_values(array_filter($rows, static fn(array $r): bool => trim($r[1]) !== ''));
    }

    private static function date(string $day): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        return $d === false ? '' : $d->format('d.m.Y');
    }

    /** @return list<array{0: string, 1: string}> */
    private function person(Student $s): array
    {
        $class = $s->get('class') !== '' ? $s->get('class') : \ilObjSchoolAdministration::lookupClassTitle($this->objId);
        $born = $s->birthDate();
        $minor = $s->isMinorOn(new \DateTimeImmutable('today'));
        $offices = [];
        foreach ((new ClassOffices($this->db, $this->objId))->all() as $office => $h) {
            if (in_array($office, ClassOffices::STUDENT_OFFICES, true) && $h['student_id'] === $s->id) {
                $offices[] = $this->txt('ov_office_' . $office);
            }
        }
        return self::filled([
            [$this->txt('rep_class'), $class],
            [$this->txt('rep_born'), ($born?->format('d.m.Y') ?? '') . ($minor === null ? '' : ($born === null ? '' : ', ') . $this->txt($minor ? 'abs_minor' : 'abs_adult'))],
            [$this->txt('sum_auto_office'), implode(', ', $offices)],
            [$this->txt('rep_company'), implode(', ', array_filter([$s->get('c_name'), $s->get('c_contact')]))],
        ]);
    }

    /** Counted like the statistics of the class book. @return list<array{0: string, 1: string}> */
    private function classBook(Entry $entry, Student $s): array
    {
        $repo = new BookRepository($this->db);
        $texts = new BookTexts($this->plugin);
        $marks = $repo->marks($entry->id, '0000-00-00', '9999-12-31');
        $lessons = $repo->lessons($entry->id, '0000-00-00', '9999-12-31');
        $own = Statistics::ofStudents($marks, $repo->closed($entry->id, '0000-00-00', '9999-12-31'), $lessons)[$s->id] ?? [];
        $counts = Statistics::count($own);
        $absent = Statistics::absent($counts);
        $days = $counts['x'] + $counts['partly'] + $absent;
        $rows = [];
        if ($days > 0) {
            $rows[] = [$this->txt('rep_absent'), sprintf($this->txt('rep_absent_of'), $absent, $days)];
            foreach ($texts->dateLines($counts, Statistics::dates($own), $own) as [$label, $dates, $kind]) {
                // the days present would fill the page
                if ($kind !== Marks::PRESENT) {
                    $rows[] = [rtrim($label, ':'), $dates];
                }
            }
            $rows[] = [$this->txt('cb_striking'), implode("\n", array_map(static fn(array $p): string => $texts->pattern($p, true), Patterns::find($own)))];
        }
        ksort($marks);
        foreach ($marks as $day => $blocks) {
            uksort($blocks, static fn(string $a, string $b): int => (int) $a <=> (int) $b);
            $hours = [];
            foreach ($blocks as $block => $students) {
                $hours[trim($students[$s->id]['note'] ?? '')][] = (string) $block;
            }
            unset($hours['']);
            // the same remark in several hours of a day is said once
            foreach ($hours as $note => $in) {
                $where = array_filter([self::date((string) $day), implode(' ', array_map(Blocks::label(...), $in)), count($in) === 1 ? $lessons[$day][$in[0]]['subject'] ?? '' : '']);
                $rows[] = [$this->txt('cb_col_note') . ' ' . implode(', ', $where), (string) $note];
            }
        }
        return self::filled($rows);
    }

    /** Every procedure with its letters, talks and notes. @return list<array{0: string, 1: string}> */
    private function procedures(Entry $entry, Student $s): array
    {
        $repo = new ProcedureRepository($this->db);
        $keys = $this->moduleKeys('xsa_abs_student', $entry->id);
        $rows = [];
        foreach ($repo->byClass($entry->id) as $case) {
            if (($keys[$case->studentId] ?? '') !== $s->key) {
                continue;
            }
            $state = $this->txt(match ($case->status) {
                Procedure::OPEN => 'abs_case_open',
                Procedure::PAUSED => 'abs_case_paused',
                default => 'abs_case_closed',
            });
            $rows[] = [sprintf($this->txt('rep_case'), date('d.m.Y', $case->created)), $state];
            $steps = $repo->letters($case);
            usort($steps, static fn(ProcedureLetter $a, ProcedureLetter $b): int => $a->sortKey() <=> $b->sortKey());
            foreach ($steps as $l) {
                $title = $l->stageTitle !== '' ? $l->stageTitle : $this->txt('abs_kind_' . $l->kind);
                $text = [];
                if ($l->isLetter()) {
                    $text[] = match ($l->status) {
                        ProcedureLetter::SENT => sprintf($this->txt('abs_letter_state_sent'), $l->sentDay()?->format('d.m.Y') ?? ''),
                        ProcedureLetter::CANCELLED => $this->txt('abs_letter_state_cancelled'),
                        default => $this->txt('abs_letter_state_draft'),
                    };
                    $days = new AbsenceDays($l->absences, $l->letterDay());
                    $text[] = $days->count() > 0 ? sprintf($this->txt('rep_days'), $days->text()) : '';
                }
                $text[] = $l->participants;
                $text[] = $l->note;
                $rows[] = [$l->letterDay()->format('d.m.Y') . ' ' . $title, implode("\n", array_filter($text)) ?: '–'];
            }
        }
        return $rows;
    }

    /** @return list<array{0: string, 1: string}> */
    private function grades(Entry $entry, Student $s): array
    {
        $repo = new QueryRepository($this->db);
        $query = $repo->get($entry->id);
        if ($query === null) {
            return [];
        }
        foreach ($repo->students($entry->id, true) as $row) {
            if ($row['key'] !== $s->key) {
                continue;
            }
            $values = array_map(array_values(...), $repo->values($entry->id)[$row['id']] ?? []);
            $rows = array_map(static fn(array $c): array => [$c['title'], implode(', ', $values[$c['id']] ?? [])], $query->columns);
            $mean = $query->showsMean() ? $query->studentMean($values) : null;
            $rows[] = [$this->txt('rep_mean'), $mean === null ? '' : number_format($mean, 1, ',', '')];
            return self::filled($rows);
        }
        return [];
    }

    /** @return list<array{0: string, 1: string}> */
    private function promoRisk(Entry $entry, Student $s): array
    {
        $repo = new PrRepository($this->db);
        $pr = $repo->get($entry->id);
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($this->objId);
        $levels = $track > 0 ? (new LevelRepository($this->db, $this->plugin))->forTrack($track) : [];
        if ($pr === null || $levels === []) {
            return [];
        }
        foreach ($repo->students($entry->id, true) as $row) {
            if ($row['key'] !== $s->key) {
                continue;
            }
            $codes = $repo->values($entry->id)[$row['id']] ?? [];
            $level = RiskCalc::studentLevel($codes, $pr->subjects, $levels);
            return $level === null ? [] : self::filled([
                [$this->txt('rep_conference'), self::date((string) $pr->conferenceDate)],
                [$this->txt('rep_level'), $level->code . ' ' . $level->name],
                [$this->txt('rep_subjects'), implode(', ', RiskCalc::crossed($codes, $pr->subjects, $levels))],
                [$this->txt('rep_returned'), self::date($row['returned'])],
            ]);
        }
        return [];
    }

    /**
     * One row per Klassengeschäft: what is missing, else done, and the texts entered.
     *
     * @param list<Entry> $entries
     * @return list<array{0: string, 1: string}>
     */
    private function submissions(array $entries, Student $s): array
    {
        $repo = new SubmissionRepository($this->db);
        $default = $this->txt('sbm_col_done');
        $rows = [];
        foreach ($entries as $entry) {
            $columns = $repo->get($entry->id) === null ? [] : $repo->columns($entry->id);
            if ($columns === []) {
                continue;
            }
            $texts = $repo->notes($entry->id);
            $missing = Column::missing($columns, $repo->ticks($entry->id), $texts, $s->id);
            $lines = [$missing === [] ? $this->txt('rep_done') : sprintf($this->txt('sum_auto_lacks'), implode(', ', array_map(static fn(Column $c): string => $c->label($default), $missing)))];
            foreach ($columns as $c) {
                $text = $c->isCheck() ? '' : trim($texts[$c->id][$s->id] ?? '');
                if ($text !== '') {
                    $lines[] = $c->label($default) . ': ' . $text;
                }
            }
            $rows[] = [$entry->title, implode("\n", $lines)];
        }
        return $rows;
    }

    /** @return list<array{0: string, 1: string}> */
    private function filed(Student $s): array
    {
        return array_map(static fn(array $l): array => [self::date($l['date']), $l['title']], (new FiledLetters($this->db, $this->irss, $this->objId))->of([$s->id]));
    }

    /** The own columns of "Übersicht › Zusammenfassung". @return list<array{0: string, 1: string}> */
    private function ownColumns(Student $s): array
    {
        $repo = new SummaryRepository($this->db, $this->objId);
        $cells = $repo->cells();
        $rows = [];
        foreach ($repo->columns() as $id => $title) {
            $rows[] = [$title, $cells[$id][$s->id]['text'] ?? ''];
        }
        return self::filled($rows);
    }

    /** @return array<int, string> module student id => student key */
    private function moduleKeys(string $table, int $entryId): array
    {
        $set = $this->db->queryF('SELECT id, student_key FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $keys = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $keys[(int) $row['id']] = (string) $row['student_key'];
        }
        return $keys;
    }
}
