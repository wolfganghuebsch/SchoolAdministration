<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SchoolAdministration\Import\Table;

/**
 * The timetable of a class (user message 2026-12-27: "später kann es auch
 * möglich sein, einen stundenplan zu importieren … dann kann man sogar den
 * inhalt der stunde angeben"): the subject per weekday and lesson, the same
 * every week or one for odd and one for even weeks, and single planned hours
 * with subject and content. It only proposes: nothing of it is an entry of the class book.
 */
final class Timetable
{
    public const ODD = 'odd';
    public const EVEN = 'even';
    private const HOUR = ['stunde', 'stunden', 'std', 'unterrichtsstunde', 'hour', 'lesson', 'period'];
    private const WEEK = ['woche', 'kw', 'kalenderwoche', 'week'];
    private const DAY = ['datum', 'tag', 'wochentag', 'date', 'day', 'weekday'];
    private const SUBJECT = ['fach', 'kurs', 'subject', 'course'];
    private const CONTENT = ['inhalt', 'inhalt der stunde', 'thema', 'stoff', 'content', 'topic'];
    private const WEEKDAYS = [
        1 => ['montag', 'mo', 'monday', 'mon'], 2 => ['dienstag', 'di', 'tuesday', 'tue'], 3 => ['mittwoch', 'mi', 'wednesday', 'wed'],
        4 => ['donnerstag', 'do', 'thursday', 'thu'], 5 => ['freitag', 'fr', 'friday', 'fri'], 6 => ['samstag', 'sa', 'sonnabend', 'saturday', 'sat'], 7 => ['sonntag', 'so', 'sunday', 'sun'],
    ];

    /**
     * @param array{odd: array<int, array<string, string>>, even: array<int, array<string, string>>} $weeks weekday => block => subject
     * @param bool $two odd and even weeks differ, else only "odd" counts
     * @param array<string, array<string, array{subject: string, content: string}>> $days single planned hours, day => block
     * @param array{cut: int, double: int} $notes what a file had that does not fit: subjects cut, hours of one lesson with two subjects
     */
    private function __construct(public readonly array $weeks, public readonly bool $two, public readonly array $days, public readonly array $notes = ['cut' => 0, 'double' => 0])
    {
    }

    /** Only what is valid is kept; also for a posted form. */
    public static function clean(mixed $weeks, bool $two, mixed $days): self
    {
        $clean = [self::ODD => [], self::EVEN => []];
        foreach ($two ? [self::ODD, self::EVEN] : [self::ODD] as $week) {
            foreach (is_array($weeks[$week] ?? null) ? $weeks[$week] : [] as $weekday => $blocks) {
                foreach (is_array($blocks) && $weekday >= 1 && $weekday <= 7 ? $blocks : [] as $block => $subject) {
                    $subject = is_string($subject) ? self::subject($subject) : '';
                    if ($subject !== '' && Blocks::isKey((string) $block)) {
                        $clean[$week][(int) $weekday][(string) $block] = $subject;
                    }
                }
            }
        }
        $planned = [];
        foreach (is_array($days) ? $days : [] as $day => $blocks) {
            foreach (is_array($blocks) && Plan::isDate((string) $day) ? $blocks : [] as $block => $l) {
                $lesson = ['subject' => is_string($l['subject'] ?? null) ? self::subject($l['subject']) : '', 'content' => is_string($l['content'] ?? null) ? mb_substr(trim($l['content']), 0, BookRepository::TEXT_LENGTH) : ''];
                if ($lesson['subject'] . $lesson['content'] !== '' && Blocks::isKey((string) $block)) {
                    $planned[(string) $day][(string) $block] = $lesson;
                }
            }
        }
        ksort($planned);
        return new self($clean, $two && $clean[self::ODD] !== $clean[self::EVEN], $planned);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        return self::clean($data['weeks'] ?? [], (bool) ($data['two'] ?? false), $data['days'] ?? []);
    }

    public function toJson(): string
    {
        return $this->isEmpty() ? '' : (string) json_encode(['weeks' => $this->weeks, 'two' => $this->two, 'days' => $this->days], JSON_UNESCAPED_UNICODE);
    }

    public function isEmpty(): bool
    {
        return $this->weeks[self::ODD] === [] && $this->weeks[self::EVEN] === [] && $this->days === [];
    }

    /** What a file brings: a weekly plan replaces the one there, planned hours are added and updated. */
    public function with(self $file): self
    {
        $weekly = $file->weeks[self::ODD] !== [] || $file->weeks[self::EVEN] !== [];
        $days = $this->days;
        foreach ($file->days as $day => $blocks) {
            $days[$day] = $blocks + ($days[$day] ?? []);
        }
        ksort($days);
        return new self($weekly ? $file->weeks : $this->weeks, $weekly ? $file->two : $this->two, $days, $file->notes);
    }

    /** @return array{subject: string, content: string} what is planned for an hour, empty if nothing */
    public function of(string $day, string $block): array
    {
        $even = $this->two && (int) date('W', (int) strtotime($day)) % 2 === 0;
        return self::at($this->days[$day] ?? [], $block)
            ?? ['subject' => self::at($this->weeks[$even ? self::EVEN : self::ODD][(int) date('N', (int) strtotime($day))] ?? [], $block) ?? '', 'content' => ''];
    }

    /** What the sheet shows for a week, weekday and lesson. */
    public function weekly(string $week, int $weekday, string $block): string
    {
        return (string) self::at($this->weeks[$this->two ? $week : self::ODD][$weekday] ?? [], $block);
    }

    /** The hours may have been joined in another way since: then what holds the first hour. */
    private static function at(array $blocks, string $block): mixed
    {
        if (isset($blocks[$block])) {
            return $blocks[$block];
        }
        foreach ($blocks as $key => $value) {
            [$from, $to] = array_map('intval', explode('-', (string) $key));
            if ($from <= (int) $block && (int) $block <= $to) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Two forms: a sheet as on paper ("Stunde | Montag | Dienstag …", maybe
     * "Woche" with "gerade"/"ungerade"), or a list ("Tag | Stunde | Fach |
     * Inhalt"), a day being a weekday or a date.
     *
     * @return self|null null: no timetable in it
     */
    public static function fromTable(Table $table, Blocks $blocks): ?self
    {
        $columns = [];
        foreach ($table->header as $i => $head) {
            $head = self::word($head);
            foreach (['hour' => self::HOUR, 'week' => self::WEEK, 'day' => self::DAY, 'subject' => self::SUBJECT, 'content' => self::CONTENT] + self::WEEKDAYS as $name => $words) {
                if (in_array($head, $words, true)) {
                    $columns[$name] ??= $i;
                }
            }
        }
        $weekdays = array_filter($columns, is_int(...), ARRAY_FILTER_USE_KEY);
        if (!isset($columns['hour']) || $weekdays === [] && (!isset($columns['day']) || !isset($columns['subject']) && !isset($columns['content']))) {
            return null;
        }
        $weeks = [self::ODD => [], self::EVEN => []];
        $days = [];
        $two = false;
        $cut = $double = 0;
        $put = static function (array &$list, string $block, string $subject, int $hour) use (&$cut, &$double): void {
            $short = self::subject($subject);
            $cut += $short !== trim($subject) ? 1 : 0;
            if (isset($list[$block]) && $list[$block] !== $short) {
                $double += $hour > (int) $block ? 1 : 0;
                return;
            }
            $list[$block] = $short;
        };
        $hours = null;
        foreach ($table->rows as $row) {
            $cell = static fn(string|int $name): string => trim((string) ($row[$columns[$name] ?? -1] ?? ''));
            // the hour stands only in the first of several rows
            $hours = self::hours($cell('hour')) ?? ($cell('hour') === '' ? $hours : null);
            if ($hours === null) {
                continue;
            }
            $in = [];
            foreach (array_map('strval', array_keys($blocks->all())) as $block) {
                [$from, $to] = array_map('intval', explode('-', $block));
                if ($from <= $hours[1] && $to >= $hours[0]) {
                    $in[] = $block;
                }
            }
            $which = match (true) {
                in_array(self::word($cell('week')), ['ungerade', 'u', 'odd', 'a', '1'], true) => [self::ODD],
                in_array(self::word($cell('week')), ['gerade', 'g', 'even', 'b', '2'], true) => [self::EVEN],
                default => [self::ODD, self::EVEN],
            };
            $two = $two || count($which) === 1;
            foreach ($in as $block) {
                foreach ($which as $week) {
                    foreach ($weekdays as $weekday => $i) {
                        if (self::filled($cell($weekday))) {
                            $weeks[$week][$weekday] ??= [];
                            $put($weeks[$week][$weekday], $block, $cell($weekday), $hours[0]);
                        }
                    }
                }
                if ($weekdays !== []) {
                    continue;
                }
                $date = self::day($cell('day'));
                $weekday = self::weekday($cell('day'));
                if ($date !== null && $cell('subject') . $cell('content') !== '') {
                    $subject = isset($days[$date][$block]) ? [$block => $days[$date][$block]['subject']] : [];
                    if ($cell('subject') !== '') {
                        $put($subject, $block, $cell('subject'), $hours[0]);
                    }
                    $content = array_filter([$days[$date][$block]['content'] ?? '', $cell('content')], static fn(string $c): bool => $c !== '');
                    $days[$date][$block] = ['subject' => $subject[$block] ?? '', 'content' => implode("\n", array_unique($content))];
                } elseif ($weekday !== null && $cell('subject') !== '') {
                    foreach ($which as $week) {
                        $weeks[$week][$weekday] ??= [];
                        $put($weeks[$week][$weekday], $block, $cell('subject'), $hours[0]);
                    }
                }
            }
        }
        $all = self::clean($weeks, $two, $days);
        return $all->isEmpty() ? null : new self($all->weeks, $all->two, $all->days, ['cut' => $cut, 'double' => $double]);
    }

    private static function word(string $text): string
    {
        return trim(mb_strtolower($text), " \n\r\t.:");
    }

    /** A dash stands for a free hour. */
    private static function filled(string $cell): bool
    {
        return trim($cell, " -–—\n") !== '';
    }

    private static function subject(string $text): string
    {
        return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, BookRepository::SUBJECT_LENGTH));
    }

    /** "1", "3.", "1./2.", "1-2"; Excel likes to make a date of "1-2" or "1./2.". @return array{0: int, 1: int}|null */
    private static function hours(string $text): ?array
    {
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.\d{2,4}$/', $text, $m) !== 1
            && preg_match('/^(\d{1,2})(?![\d:])\.?\s*(?:[-–\/]\s*(\d{1,2})(?![\d:]))?/u', $text, $m) !== 1) {
            return null;
        }
        $hours = [(int) $m[1], (int) ($m[2] ?? $m[1])];
        return $hours[0] >= 1 && $hours[0] <= $hours[1] && $hours[1] <= Blocks::MAX_HOURS ? $hours : null;
    }

    private static function day(string $text): ?string
    {
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})\b/', $text, $m) === 1) {
            $text = sprintf('%04d-%02d-%02d', (int) $m[3] + (strlen($m[3]) === 2 ? 2000 : 0), $m[2], $m[1]);
        }
        $text = substr($text, 0, 10);
        return Plan::isDate($text) ? $text : null;
    }

    private static function weekday(string $text): ?int
    {
        foreach (self::WEEKDAYS as $n => $words) {
            if (in_array(self::word($text), $words, true)) {
                return $n;
            }
        }
        return null;
    }

    /**
     * The timetable as an Excel file, in the form that can be read again.
     *
     * @param array<int, string> $weekdays number => name
     * @param array{hour: string, week: string, odd: string, even: string} $words
     */
    public function sheet(array $weekdays, Blocks $blocks, array $words): string
    {
        $rows = [[$words['hour'], ...($this->two ? [$words['week']] : []), ...array_values($weekdays)]];
        foreach (array_map('strval', array_keys($blocks->all())) as $block) {
            foreach ($this->two ? [self::ODD, self::EVEN] : [self::ODD] as $week) {
                $rows[] = [Blocks::label($block), ...($this->two ? [$words[$week]] : []), ...array_map(fn(int $d): string => (string) self::at($this->weeks[$week][$d] ?? [], $block), array_keys($weekdays))];
            }
        }
        return self::file($rows, [10, ...array_fill(0, count($rows[0]) - 1, 14)]);
    }

    /**
     * The planned hours as an Excel file: day, hour, subject, content.
     *
     * @param list<string> $head
     * @param array{0: string, 1: string, 2: string, 3: string} $example used while nothing is planned
     */
    public function list(array $head, array $example): string
    {
        $rows = [$head];
        foreach ($this->days as $day => $blocks) {
            foreach ($blocks as $block => $l) {
                $rows[] = [date('d.m.Y', (int) strtotime((string) $day)), Blocks::label((string) $block), $l['subject'], $l['content']];
            }
        }
        return self::file(count($rows) === 1 ? [$head, $example] : $rows, [14, 10, 14, 70]);
    }

    /** All cells as text, so that Excel makes no date of "1./2.". @param list<list<string>> $rows @param list<int> $widths */
    private static function file(array $rows, array $widths): string
    {
        $file = new Spreadsheet();
        $sheet = $file->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING);
            }
        }
        foreach ($widths as $c => $width) {
            $sheet->getColumnDimensionByColumn($c + 1)->setWidth($width);
        }
        $sheet->getStyle([1, 1, count($rows[0]), 1])->getFont()->setBold(true);
        $sheet->getStyle([1, 1, count($rows[0]), 500])->getNumberFormat()->setFormatCode('@');
        $sheet->freezePane('A2');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_tt');
        try {
            (new Xlsx($file))->save($tmp);
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
            $file->disconnectWorksheets();
        }
    }
}
