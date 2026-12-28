<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\Pdf\PdfTable;

/** The class book as a PDF: statistics, the dates of every student, then week by week the lessons and the attendance, at the end the changes. */
final class BookPdf
{
    /** The colours of the page (templates/css/class_book.css): background, text. */
    private const COLORS = [
        Marks::PRESENT => [[217, 238, 223], [29, 91, 51]],
        Marks::OPEN => [[192, 86, 0], [255, 255, 255]],
        Marks::LATE => [[255, 212, 59], [61, 48, 0]],
        Marks::IGNORED => [[107, 107, 107], [255, 255, 255]],
        Marks::EXCUSED => [[42, 110, 187], [255, 255, 255]],
        Marks::CERTIFICATE => [[15, 116, 128], [255, 255, 255]],
        Marks::UNEXCUSED => [[179, 38, 30], [255, 255, 255]],
    ];
    private const DAY_FILL = [243, 246, 250];
    private const NAME_WIDTH = 48.0;

    public static function bytes(BookContents $book): string
    {
        $asOf = sprintf($book->txt('cb_backup_as_of'), date('d.m.Y H:i'));
        $pdf = new PdfTable($book->title() . ' · ' . $asOf, $book->txt('cb_backup_page'));
        $pdf->heading($book->title(), 16);
        $pdf->paragraph(implode(' · ', array_filter([$book->period(), $asOf])));
        $legend = [];
        foreach (Marks::ALL as $mark) {
            $legend[] = ['text' => Marks::show($mark) . ' ' . $book->txt('cb_mark_' . strtolower($mark))] + self::colors($mark);
        }
        $pdf->chips($legend);
        self::statistics($pdf, $book);
        self::weeks($pdf, $book);
        self::changes($pdf, $book);
        return $pdf->bytes();
    }

    /** @return array{fill: list<int>, color: list<int>} */
    private static function colors(string $mark): array
    {
        return ['fill' => self::COLORS[$mark][0], 'color' => self::COLORS[$mark][1]];
    }

    private static function statistics(PdfTable $pdf, BookContents $book): void
    {
        $statistics = $book->statistics();
        $pdf->heading($book->txt('cb_tab_stats'));
        $center = static fn(int|string $value, array $more = []): array => ['text' => (string) $value, 'align' => 'C'] + $more;
        $head = [$book->txt('sbm_col_student'), $center($book->txt('cb_stat_x')), $center($book->txt('cb_stat_partly')), $center($book->txt('cb_stat_absent'))];
        foreach (Statistics::ABSENT as $mark) {
            $head[] = $center(Marks::show($mark), self::colors($mark));
        }
        array_push($head, $center(Marks::show(Marks::LATE), self::colors(Marks::LATE)), $center($book->txt('cb_stat_minutes')), $book->txt('cb_striking'));
        $rows = [];
        foreach ($book->students as $id => $name) {
            $s = $statistics[$id];
            $row = [$name, $center($s['counts']['x']), $center($s['counts']['partly']), $center($s['absent'])];
            foreach ([...Statistics::ABSENT, Marks::LATE, 'minutes'] as $kind) {
                $row[] = $center($s['counts'][$kind] ?: '');
            }
            $row[] = $s['striking'];
            $rows[] = $row;
        }
        $pdf->table([55, 16, 18, 18, 12, 12, 12, 12, 12, 18, 88], $head, $rows);

        $rows = [];
        foreach ($book->students as $id => $name) {
            // the days present fill pages and stand in the attendance of every week
            $lines = array_filter($statistics[$id]['lines'], static fn(array $l): bool => $l[2] !== Marks::PRESENT);
            foreach (array_values($lines) as $i => [$label, $dates]) {
                $rows[] = [['text' => $name] + ($i === 0 ? ['bold' => true] : ['color' => [120, 120, 120]]), $label, $dates];
            }
        }
        if ($rows !== []) {
            $pdf->heading($book->txt('cb_backup_dates'));
            $pdf->table([48, 55, 170], [$book->txt('sbm_col_student'), '', $book->txt('cb_stat_days')], $rows);
        }
    }

    private static function weeks(PdfTable $pdf, BookContents $book): void
    {
        foreach ($book->weeks() as $days) {
            $pdf->newPage();
            $last = $days[count($days) - 1];
            $pdf->heading(BookTexts::date($days[0]) . ($last !== $days[0] ? ' – ' . BookTexts::date($last) : ''));
            $rows = [];
            foreach ($days as $day) {
                $rows[] = [['text' => $book->texts->dayName($day) . ', ' . BookTexts::date($day), 'bold' => true, 'fill' => self::DAY_FILL]];
                foreach ($book->blocks($day) as $block) {
                    $l = $book->lesson($day, $block);
                    $rows[] = [$book->hour($block) . ($l['closed'] ? '' : "\n" . $book->txt('cb_open_short')), ['text' => $l['subject'], 'bold' => true], self::content($book, $l), $l['absent'], $l['notes'], $l['author']];
                }
            }
            $pdf->table([23, 23, 82, 52, 60, 33], [$book->txt('cb_hour'), $book->txt('cb_subject'), $book->txt('cb_content'), $book->txt('cb_col_absent'), $book->txt('cb_col_notes'), $book->txt('cb_entered_by_title')], $rows);
            self::attendance($pdf, $book, $days);
        }
    }

    /** Content, task and material in one cell. */
    private static function content(BookContents $book, array $lesson): string
    {
        return implode("\n", array_filter([
            $lesson['content'],
            $lesson['task'] . $lesson['due'] === '' ? '' : trim($book->texts->taskLabel($lesson) . ' ' . $lesson['task']),
            $lesson['material'] === '' ? '' : $book->txt('cb_material') . ': ' . str_replace("\n", ', ', $lesson['material']),
        ], static fn(string $t): bool => $t !== ''));
    }

    /** @param list<string> $days one week */
    private static function attendance(PdfTable $pdf, BookContents $book, array $days): void
    {
        $columns = [];
        $head = [$book->txt('cb_col_mark')];
        foreach ($days as $day) {
            foreach (array_filter($book->blocks($day), static fn(string $b): bool => isset($book->marks[$day][$b])) as $block) {
                $columns[] = [$day, $block];
                $head[] = ['text' => mb_substr($book->texts->dayName($day), 0, 2) . "\n" . Blocks::label($block), 'align' => 'C'];
            }
        }
        if ($columns === []) {
            return;
        }
        $rows = [];
        foreach ($book->students as $id => $name) {
            $row = [$name];
            foreach ($columns as [$day, $block]) {
                $mark = $book->mark($day, $block, $id);
                $row[] = ['text' => Marks::show($mark), 'align' => 'C'] + ($mark !== '' ? self::colors($mark[0]) : []);
            }
            $rows[] = $row;
        }
        $width = min(16.0, ($pdf->width() - self::NAME_WIDTH) / count($columns));
        $pdf->table([self::NAME_WIDTH, ...array_fill(0, count($columns), $width)], $head, $rows, $width < 9 ? 6 : 7.5, true);
    }

    private static function changes(PdfTable $pdf, BookContents $book): void
    {
        $changes = $book->changes();
        if ($changes === []) {
            return;
        }
        $pdf->newPage();
        $pdf->heading($book->txt('cb_history'));
        $rows = array_map(static fn(array $c): array => [
            BookTexts::date($c['day']), $c['blocks'], $c['what'], $c['old'] . ' → ' . $c['new'], $c['who'], date('d.m.Y H:i', $c['time']),
        ], $changes);
        $pdf->table([22, 22, 55, 100, 42, 32], [$book->txt('cb_col_day'), $book->txt('cb_hour'), '', $book->txt('cb_change'), $book->txt('cb_who'), $book->txt('cb_when')], $rows);
    }
}
