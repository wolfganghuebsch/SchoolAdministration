<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

/**
 * One grade query (an entry of the module Notenabfrage). Columns and scale
 * are a copy of the chosen template and scale: later changes there do not
 * touch a running query. Every column has a stable id, so grades stay with
 * their column when columns are renamed or reordered.
 */
final class GradeQuery
{
    /**
     * @param list<array{0: string, 1: float}>                      $scale   label, number
     * @param list<array{id: int, title: string, weight: float, usr?: int}> $columns usr: teacher of the column (0: none, kind "all")
     */
    public function __construct(
        public readonly int $entryId,
        public int $createdBy = 0,
        public string $classTitle = '',
        public string $kind = GradeTemplate::KIND_ALL,
        public array $scale = [],
        public array $columns = [],
        public bool $othersVisible = true,
        public bool $mean = true,
        public bool $weighted = false,
        public ?string $deadline = null,
        public int $lastActivity = 0,
        /** Off: any entry is allowed, means count only whole numbers (user decision 2026-12-16). */
        public bool $useScale = true,
        /** Mail to the creator once every grade is entered. */
        public bool $notifyComplete = false,
        public bool $completeNotified = false
    ) {
    }

    public function isAssess(): bool
    {
        return $this->kind === GradeTemplate::KIND_ASSESS;
    }

    /** Former kind "alle bewerten": every teacher gives her own grade in every column. */
    public function gradesPerTeacher(): bool
    {
        return $this->kind === GradeTemplate::KIND_ALL;
    }

    /** @return array<int, list<int>> usr id => column ids, from the teachers of the columns */
    public function membersFromColumns(): array
    {
        $members = [];
        foreach ($this->columns as $c) {
            if (($c['usr'] ?? 0) > 0) {
                $members[$c['usr']][] = $c['id'];
            }
        }
        return $members;
    }

    public function isSubjects(): bool
    {
        return $this->kind === GradeTemplate::KIND_SUBJECTS;
    }

    /** The mean is shown only with a grade scale (user decision 2026-12-16: no scale = any entry, no mean). */
    public function showsMean(): bool
    {
        return $this->mean && $this->useScale && $this->scale !== [];
    }

    /** Number of a grade label (case and spaces ignored), null if it is not in the scale. */
    public function numberOf(string $label): ?float
    {
        if (!$this->useScale) {
            $label = trim($label);
            return preg_match('/^\d+$/', $label) === 1 ? (float) $label : null;
        }
        $label = mb_strtolower(str_replace(' ', '', $label));
        foreach ($this->scale as [$l, $n]) {
            if (mb_strtolower(str_replace(' ', '', (string) $l)) === $label) {
                return (float) $n;
            }
        }
        return null;
    }

    /** The label as written in the scale ("2+" for "2 +"), null if unknown. */
    public function canonical(string $label): ?string
    {
        if (!$this->useScale) {
            // any entry, as written
            return mb_substr(trim($label), 0, 20);
        }
        $label = mb_strtolower(str_replace(' ', '', $label));
        foreach ($this->scale as [$l]) {
            if (mb_strtolower(str_replace(' ', '', (string) $l)) === $label) {
                return (string) $l;
            }
        }
        return null;
    }

    /**
     * Columns from "Titel = Gewicht" lines: a title that is already a column
     * keeps its id (and its grades), new titles get new ids.
     *
     * @param list<array{0: string, 1: float, 2?: int}> $parsed title, weight, teacher
     * @return list<array{id: int, title: string, weight: float, usr: int}>
     */
    public function mergeColumns(array $parsed): array
    {
        $byTitle = [];
        $next = 1;
        foreach ($this->columns as $c) {
            $byTitle[mb_strtolower($c['title'])] = $c['id'];
            $next = max($next, $c['id'] + 1);
        }
        $columns = [];
        foreach ($parsed as $p) {
            [$title, $weight] = $p;
            $id = $byTitle[mb_strtolower($title)] ?? $next++;
            $columns[] = ['id' => $id, 'title' => $title, 'weight' => (float) $weight, 'usr' => (int) ($p[2] ?? 0)];
        }
        return $columns;
    }

    /**
     * Kind "Einschätzung": one column per teacher, named after her. A
     * teacher keeps her column (and its grades) by her account.
     *
     * @param array<int, string> $teachers usr id => name
     * @return list<array{id: int, title: string, weight: float, usr: int}>
     */
    public function teacherColumns(array $teachers): array
    {
        $byUser = [];
        $next = 1;
        foreach ($this->columns as $c) {
            if (($c['usr'] ?? 0) > 0) {
                $byUser[$c['usr']] = $c['id'];
            }
            $next = max($next, $c['id'] + 1);
        }
        $columns = [];
        foreach ($teachers as $usrId => $name) {
            $columns[] = ['id' => $byUser[$usrId] ?? $next++, 'title' => $name, 'weight' => 1.0, 'usr' => (int) $usrId];
        }
        return $columns;
    }

    public function columnLines(): string
    {
        return implode("\n", array_map(
            static fn(array $c): string => $c['weight'] === 1.0 ? $c['title'] : $c['title'] . ' = ' . GradeScale::number($c['weight']),
            $this->columns
        ));
    }

    /**
     * Mean of one student over the columns: per column the number (subjects)
     * or the mean of all teachers (kind "all"); weighted if switched on.
     *
     * @param array<int, list<string>> $byColumn column id => grade labels
     */
    public function studentMean(array $byColumn): ?float
    {
        $values = [];
        foreach ($this->columns as $c) {
            $mean = $this->cellMean($byColumn[$c['id']] ?? []);
            if ($mean !== null) {
                $values[] = [$mean, $c['weight']];
            }
        }
        return GradeTemplate::mean($values, $this->weighted);
    }

    /**
     * Mean of the grades of one cell (several teachers in kind "all"),
     * unknown labels left out.
     *
     * @param list<string> $labels
     */
    public function cellMean(array $labels): ?float
    {
        $values = [];
        foreach ($labels as $label) {
            $n = $this->numberOf($label);
            if ($n !== null) {
                $values[] = [$n, 1.0];
            }
        }
        if ($values === []) {
            return null;
        }
        // one grade: its exact number (e.g. 1,7 for "2+"), several: the mean
        return count($values) === 1 ? $values[0][0] : GradeTemplate::mean($values, false);
    }
}
