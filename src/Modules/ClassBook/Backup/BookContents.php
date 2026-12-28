<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Changes;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Gui\Material;
use SchoolAdministration\Modules\ClassBook\Data\Patterns;
use SchoolAdministration\Modules\ClassBook\Data\Plan;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\School\RecordEditor;

/**
 * Everything a class book holds, as plain text for its backup (user message
 * 2026-12-27, "die sicherungen beinhalten immer alles"): the same numbers
 * and words as on its pages, so that the PDF and the Excel file agree.
 */
final class BookContents
{
    private const FIRST = '0000-00-00';
    private const LAST = '9999-12-31';

    public readonly BookTexts $texts;
    public readonly string $class;
    /** @var array<int, string> id => "Last, First", by name; archived ones if the book has entries of them */
    public readonly array $students;
    /** @var array<string, array<string, array<int, array{mark: string, minutes: int, note: string, excuse: string}>>> day => block => student id => mark */
    public readonly array $marks;
    /** @var array<string, array<string, array{subject: string, content: string, task: string, due: string, material: list<array{id: int, ref: int, title: string}>}>> */
    public readonly array $lessons;
    /** @var array<string, array<string, true>> */
    public readonly array $closed;
    /** @var array<string, array<string, array{user: int, time: int}>> */
    private readonly array $authors;
    /** @var array<int, string> */
    private array $names = [];

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin, private readonly Entry $entry)
    {
        $repo = new BookRepository($db);
        $this->texts = new BookTexts($plugin);
        Marks::useSymbols((new ClassBookSettings())->symbols());
        $this->class = \ilObjSchoolAdministration::lookupClassTitle($entry->objId);
        $this->marks = $repo->marks($entry->id, self::FIRST, self::LAST);
        $this->lessons = $repo->lessons($entry->id, self::FIRST, self::LAST);
        $this->closed = $repo->closed($entry->id, self::FIRST, self::LAST);
        $this->authors = $repo->authors($entry->id, self::FIRST, self::LAST);
        $this->students = $this->names($entry->objId);
    }

    /** @return array<int, string> */
    private function names(int $objId): array
    {
        $entered = [];
        foreach ($this->marks as $blocks) {
            foreach ($blocks as $students) {
                $entered += $students;
            }
        }
        $editor = new RecordEditor($this->db, $objId, 0);
        $name = static fn(Student $s): string => trim($s->lastName() . ', ' . $s->firstName(), ', ');
        $list = [];
        foreach ($editor->students() as $s) {
            $list[$s->id] = $name($s);
        }
        foreach ($editor->archivedStudents() as $s) {
            if (isset($entered[$s->id])) {
                $list[$s->id] = $name($s);
            }
        }
        // entries of somebody no longer in the list are never left out
        foreach (array_keys(array_diff_key($entered, $list)) as $id) {
            $list[$id] = '– (' . $id . ')';
        }
        uasort($list, static fn(string $a, string $b): int => strcoll(mb_strtolower($a), mb_strtolower($b)));
        return $list;
    }

    public function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** "Klassenbuch BFS1", the title of the entry if it says more. */
    public function title(): string
    {
        return str_contains($this->entry->title, $this->class) ? $this->entry->title : trim($this->entry->title . ' ' . $this->class);
    }

    public function period(): string
    {
        $periods = array_map(
            static fn(array $p): string => BookTexts::date($p['from']) . ' – ' . BookTexts::date($p['to']),
            (new BookRepository($this->db))->periods($this->entry->id)
        );
        return implode(', ', $periods);
    }

    /** @return list<string> every day with entries, in order */
    public function days(): array
    {
        $days = array_keys($this->marks + $this->lessons);
        sort($days);
        return array_map('strval', $days);
    }

    /** @return list<list<string>> the days with entries, week by week */
    public function weeks(): array
    {
        $weeks = [];
        foreach ($this->days() as $day) {
            $weeks[Plan::monday($day)][] = $day;
        }
        return array_values($weeks);
    }

    /** @return list<string> the hours of a day with entries, in order */
    public function blocks(string $day): array
    {
        $blocks = array_map('strval', array_keys(($this->marks[$day] ?? []) + ($this->lessons[$day] ?? [])));
        usort($blocks, static fn(string $a, string $b): int => array_map('intval', explode('-', $a)) <=> array_map('intval', explode('-', $b)));
        return $blocks;
    }

    /** @return array{subject: string, content: string, task: string, due: string, material: string, absent: string, notes: string, author: string, closed: bool} */
    public function lesson(string $day, string $block): array
    {
        $absent = [];
        $notes = [];
        $marks = $this->marks[$day][$block] ?? [];
        foreach ($this->students as $id => $name) {
            $m = $marks[$id] ?? null;
            if ($m === null) {
                continue;
            }
            $late = $m['mark'] === Marks::LATE;
            if (Marks::isAbsent($m['mark'])) {
                $absent[] = Marks::show($m['mark']) . ' ' . $name;
            }
            if ($m['note'] !== '' || $late) {
                $notes[] = ($late ? Marks::show(Marks::text($m['mark'], $m['minutes'], $m['excuse'])) . ' ' : '') . $name . ($m['note'] !== '' ? ': ' . $m['note'] : '');
            }
        }
        $entered = array_filter($marks, static fn(array $m): bool => Marks::counts($m['mark'])) !== [];
        $lesson = $this->lessons[$day][$block] ?? BookRepository::NO_LESSON;
        $author = $this->authors[$day][$block]['user'] ?? null;
        $files = new Material($this->plugin);
        $lesson['material'] = implode("\n", array_map($files->title(...), $lesson['material']));
        return $lesson + [
            'absent' => $absent === [] && $entered ? '–' : implode("\n", $absent),
            'notes' => implode("\n", $notes),
            'author' => $author === null ? '' : $this->userName($author),
            'closed' => isset($this->closed[$day][$block]),
        ];
    }

    /** "V 10, E", codes; Marks::show() gives them as on the pages. */
    public function mark(string $day, string $block, int $studentId): string
    {
        $m = $this->marks[$day][$block][$studentId] ?? null;
        return $m === null ? '' : Marks::text($m['mark'], $m['minutes'], $m['excuse']);
    }

    /** @return array<int, array{counts: array<string, int>, absent: int, lines: list<array{0: string, 1: string, 2: string}>, striking: string}> student id => numbers and dates */
    public function statistics(): array
    {
        $list = [];
        $all = Statistics::ofStudents($this->marks, $this->closed, $this->lessons);
        foreach (array_keys($this->students) as $id) {
            $own = $all[$id] ?? [];
            $counts = Statistics::count($own);
            $list[$id] = [
                'counts' => $counts,
                'absent' => Statistics::absent($counts),
                'lines' => $this->texts->dateLines($counts, Statistics::dates($own), $own),
                'striking' => implode("\n", array_map(fn(array $p): string => $this->texts->pattern($p, false), Patterns::find($own))),
            ];
        }
        return $list;
    }

    /** @return list<array{day: string, blocks: string, time: int, who: string, what: string, old: string, new: string}> every later change, oldest day first */
    public function changes(): array
    {
        $list = [];
        foreach ((new BookRepository($this->db))->allChanges($this->entry->id) as $day => $changes) {
            foreach (array_reverse(Changes::together($changes)) as $c) {
                $what = $c['student'] > 0
                    ? ($this->students[$c['student']] ?? '–') . ($c['field'] === 'note' ? ', ' . $this->txt('cb_col_note') : '')
                    : $this->txt('cb_' . $c['field']);
                if ($c['field'] === 'mark') {
                    [$c['old'], $c['new']] = [Marks::show($c['old']), Marks::show($c['new'])];
                }
                if ($c['field'] === 'due') {
                    [$c['old'], $c['new']] = array_map(static fn(string $d): string => $d === '' ? '' : BookTexts::date($d), [$c['old'], $c['new']]);
                }
                $list[] = ['day' => (string) $day, 'blocks' => implode(', ', array_map(Blocks::label(...), $c['blocks'])), 'time' => $c['time'],
                    'who' => $this->userName($c['user']), 'what' => $what, 'old' => $c['old'] !== '' ? $c['old'] : $this->txt('cb_empty_value'), 'new' => $c['new'] !== '' ? $c['new'] : $this->txt('cb_empty_value')];
            }
        }
        return $list;
    }

    /** "1./2." with its times, if the administration has them. */
    public function hour(string $block): string
    {
        $times = (new ClassBookSettings())->blocks()->all()[$block] ?? null;
        return trim(Blocks::label($block) . "\n" . ($times === null ? '' : Blocks::times($times)));
    }

    private function userName(int $id): string
    {
        return $this->names[$id] ??= $this->texts->userName($id);
    }
}
