<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Procedure\Procedure;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureLetter;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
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
 * The columns of Übersicht › Zusammenfassung the plugin fills itself
 * (user decision 2026-12-18), read only, always the current state:
 * Amt, Absentismus (running procedure, resubmission), Gefährdung (newest
 * conference), Noten (newest query), Klassengeschäfte (what is missing).
 * A column only if its module has entries in the object, and only for who
 * may see that module's data. The modules keep their own student rows; they
 * are matched by the student key (Schülernummer, else name and birth date).
 */
final class SummaryAuto
{
    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilSchoolAdministrationPlugin $plugin,
        private readonly int $objId,
        private readonly int $refId,
        private readonly int $userId,
        /** class teacher or school management */
        private readonly bool $lead
    ) {
    }

    /**
     * @param list<Student> $students the active students of the object
     * @return array<string, array{title: string, cells: array<int, string>}> column id => title and text per student id
     */
    public function columns(array $students): array
    {
        $byKey = [];
        foreach ($students as $s) {
            $byKey[$s->key] = $s->id;
        }
        $entries = (new EntryRepository($this->db))->getByObject($this->objId);
        $columns = [];
        $offices = $this->offices();
        if ($offices !== []) {
            $columns['office'] = ['title' => $this->txt('sum_auto_office'), 'cells' => $offices];
        }
        $builders = [
            'absent' => fn(): ?array => $this->absent($entries, $byKey),
            'promorisk' => fn(): ?array => $this->promoRisk($entries, $byKey),
            'grades' => fn(): ?array => $this->grades($entries, $byKey),
            'submissions' => fn(): ?array => $this->submissions($entries, $students),
        ];
        foreach ($builders as $id => $build) {
            try {
                $cells = $build();
            } catch (\Throwable) {
                // one module with a problem never breaks the sheet
                $cells = null;
            }
            if ($cells !== null) {
                $columns[$id] = ['title' => $this->txt('sum_auto_' . $id), 'cells' => $cells];
            }
        }
        return $columns;
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /**
     * Entries of a module that are switched on, newest first.
     *
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    private function of(array $entries, string $module): array
    {
        if (!ModuleRegistry::isEnabled($module)) {
            return [];
        }
        $list = array_values(array_filter($entries, static fn(Entry $e): bool => $e->module === $module));
        usort($list, static fn(Entry $a, Entry $b): int => $b->id <=> $a->id);
        return $list;
    }

    /** @return array<int, string> */
    private function offices(): array
    {
        $cells = [];
        foreach ((new ClassOffices($this->db, $this->objId))->all() as $office => $h) {
            if (in_array($office, ClassOffices::STUDENT_OFFICES, true) && $h['student_id'] > 0) {
                $cells[$h['student_id']] = $this->txt('ov_office_' . $office);
            }
        }
        return $cells;
    }

    /**
     * Running procedure: the last step and whether it is sent, resting, the resubmission.
     *
     * @param list<Entry> $entries
     * @param array<string, int> $byKey
     * @return array<int, string>|null
     */
    private function absent(array $entries, array $byKey): ?array
    {
        $list = $this->of($entries, AbsentModule::ID);
        if ($list === []) {
            return null;
        }
        $module = ModuleRegistry::get(AbsentModule::ID, $this->plugin);
        $list = array_values(array_filter($list, fn(Entry $e): bool => !$module instanceof ProtectedEntries || $module->mayAccess($e, $this->userId)));
        if ($list === []) {
            return null;
        }
        $repo = new ProcedureRepository($this->db);
        $cells = [];
        foreach ($list as $entry) {
            $keys = $this->moduleKeys('xsa_abs_student', $entry->id);
            foreach ($repo->running($entry->id) as $p) {
                $sid = $byKey[$keys[$p->studentId] ?? ''] ?? 0;
                if ($sid === 0 || isset($cells[$sid])) {
                    continue;
                }
                $parts = [];
                $last = ProcedureLetter::lastStep($repo->letters($p));
                if ($last !== null) {
                    $parts[] = $last->stageTitle . ($last->status === ProcedureLetter::DRAFT ? ' (' . $this->txt('sum_auto_draft') . ')' : '');
                } else {
                    $parts[] = $this->txt('sum_auto_started');
                }
                if ($p->status === Procedure::PAUSED) {
                    $parts[] = $this->txt('sum_auto_paused');
                }
                $resubmit = $p->resubmitDay();
                if ($resubmit !== null) {
                    $parts[] = sprintf($this->txt('sum_auto_resubmit'), $resubmit->format('d.m.'));
                }
                $cells[$sid] = implode(', ', $parts);
            }
        }
        return $cells;
    }

    /**
     * Newest conference: level and crossed subjects. Class teachers and the school management only.
     *
     * @param list<Entry> $entries
     * @param array<string, int> $byKey
     * @return array<int, string>|null
     */
    private function promoRisk(array $entries, array $byKey): ?array
    {
        $list = $this->of($entries, PromoRiskModule::ID);
        if ($list === [] || !$this->lead) {
            return null;
        }
        $entry = $list[0];
        $repo = new PrRepository($this->db);
        $pr = $repo->get($entry->id);
        if ($pr === null) {
            return [];
        }
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($this->objId);
        $levelRepo = new LevelRepository($this->db, $this->plugin);
        // exactly as the module: without a Bildungsgang no levels
        $levels = $track > 0 ? $levelRepo->forTrack($track) : [];
        if ($levels === []) {
            return [];
        }
        $keys = [];
        foreach ($repo->students($entry->id, true) as $s) {
            $keys[$s['id']] = $s['key'];
        }
        $cells = [];
        foreach ($repo->values($entry->id) as $prStudent => $codes) {
            $sid = $byKey[$keys[$prStudent] ?? ''] ?? 0;
            $level = RiskCalc::studentLevel($codes, $pr->subjects, $levels);
            if ($sid === 0 || $level === null) {
                continue;
            }
            $subjects = RiskCalc::crossed($codes, $pr->subjects, $levels);
            $cells[$sid] = sprintf($this->txt('sum_auto_level'), $level->code) . ($subjects !== [] ? ' (' . implode(', ', $subjects) . ')' : '');
        }
        return $cells;
    }

    /**
     * Newest query: the mean, or how many grades are missing. Who may see it: class teachers, the school management, the invited teachers.
     *
     * @param list<Entry> $entries
     * @param array<string, int> $byKey
     * @return array<int, string>|null
     */
    private function grades(array $entries, array $byKey): ?array
    {
        $list = $this->of($entries, GradesModule::ID);
        if ($list === []) {
            return null;
        }
        $entry = $list[0];
        $repo = new QueryRepository($this->db);
        $query = $repo->get($entry->id);
        // as in the module: other teachers only if invited and "Noten der anderen sichtbar"
        if (!$this->lead && ($query === null || !$query->othersVisible || ($repo->invited($entry->id)[$this->userId] ?? 0) === 0)) {
            return null;
        }
        if ($query === null || $query->columns === []) {
            return [];
        }
        $values = $repo->values($entry->id);
        $cells = [];
        foreach ($repo->students($entry->id) as $s) {
            $sid = $byKey[$s['key']] ?? 0;
            if ($sid === 0) {
                continue;
            }
            $byColumn = array_map(static fn(array $byUser): array => array_values($byUser), $values[$s['id']] ?? []);
            $missing = count(array_filter($query->columns, static fn(array $c): bool => ($byColumn[$c['id']] ?? []) === []));
            $mean = $query->showsMean() ? $query->studentMean($byColumn) : null;
            if ($missing > 0) {
                $cells[$sid] = sprintf($this->txt('sum_auto_missing'), $missing);
            } elseif ($mean !== null) {
                $cells[$sid] = sprintf($this->txt('sum_auto_mean'), number_format($mean, 1, ',', ''));
            } else {
                $cells[$sid] = $this->txt('sum_auto_complete');
            }
        }
        return $cells;
    }

    /**
     * What is missing in the Klassengeschäfte that were announced.
     *
     * @param list<Entry> $entries
     * @param list<Student> $students
     * @return array<int, string>|null
     */
    private function submissions(array $entries, array $students): ?array
    {
        $list = $this->of($entries, SubmissionsModule::ID);
        if ($list === []) {
            return null;
        }
        $repo = new SubmissionRepository($this->db);
        $default = $this->txt('sbm_col_done');
        $missing = [];
        foreach (array_reverse($list) as $entry) {
            $s = $repo->get($entry->id);
            if ($s === null || $s->sent === 0) {
                continue;
            }
            $columns = $repo->columns($entry->id);
            $ticks = $repo->ticks($entry->id);
            $texts = $repo->notes($entry->id);
            foreach ($students as $st) {
                $gaps = Column::missing($columns, $ticks, $texts, $st->id);
                if ($gaps !== []) {
                    $missing[$st->id][] = Column::missingText($columns, $gaps, $entry->title, $default);
                }
            }
        }
        return array_map(fn(array $items): string => sprintf($this->txt('sum_auto_lacks'), implode(', ', $items)), $missing);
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
