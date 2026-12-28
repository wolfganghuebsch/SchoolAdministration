<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;

/** The class book as an Excel file: one sheet each for statistics, dates, lessons, attendance (hours in rows, students in columns) and changes. Dates are real dates, to sort and filter. */
final class BookXlsx
{
    private const HEAD = 'E4EAF1';
    /** Background and text of the marks, as on the page. */
    private const COLORS = [
        Marks::OPEN => ['C05600', 'FFFFFF'], Marks::LATE => ['FFD43B', '3D3000'], Marks::IGNORED => ['6B6B6B', 'FFFFFF'],
        Marks::EXCUSED => ['2A6EBB', 'FFFFFF'], Marks::CERTIFICATE => ['0F7480', 'FFFFFF'], Marks::UNEXCUSED => ['B3261E', 'FFFFFF'],
    ];

    public static function bytes(BookContents $book): string
    {
        $file = new Spreadsheet();
        $file->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $file->removeSheetByIndex(0);
        self::statistics($file, $book);
        self::lessons($file, $book);
        self::attendance($file, $book);
        self::changes($file, $book);
        $file->setActiveSheetIndex(0);
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_cb');
        try {
            (new Xlsx($file))->save($tmp);
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
            $file->disconnectWorksheets();
        }
    }

    private static function statistics(Spreadsheet $file, BookContents $book): void
    {
        $statistics = $book->statistics();
        $head = [$book->txt('sbm_col_student'), $book->txt('cb_stat_x'), $book->txt('cb_stat_partly'), $book->txt('cb_stat_absent')];
        foreach ([...Statistics::ABSENT, Marks::LATE] as $mark) {
            $head[] = Marks::show($mark) . ' ' . $book->txt('cb_mark_' . strtolower($mark));
        }
        array_push($head, $book->txt('cb_sum_minutes'), $book->txt('cb_striking'));
        $rows = [];
        $dates = [];
        foreach ($book->students as $id => $name) {
            $s = $statistics[$id];
            $c = $s['counts'];
            $rows[] = [$name, $c['x'], $c['partly'], $s['absent'], ...array_map(static fn(string $kind): int => $c[$kind], [...Statistics::ABSENT, Marks::LATE, 'minutes']), $s['striking']];
            foreach ($s['lines'] as [$label, $days]) {
                $dates[] = [$name, rtrim($label, ':'), $days];
            }
        }
        $sheet = self::sheet($file, $book->txt('cb_tab_stats'), $head, $rows, [28, 10, 10, 10, 14, 14, 14, 14, 14, 14, 45], [
            $book->title(), implode(' · ', array_filter([$book->period(), sprintf($book->txt('cb_backup_as_of'), date('d.m.Y H:i'))])),
        ]);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        self::sheet($file, $book->txt('cb_backup_dates'), [$book->txt('sbm_col_student'), $book->txt('cb_backup_kind'), $book->txt('cb_stat_days')], $dates, [28, 42, 110]);
    }

    private static function lessons(Spreadsheet $file, BookContents $book): void
    {
        $rows = [];
        foreach ($book->days() as $day) {
            foreach ($book->blocks($day) as $block) {
                $l = $book->lesson($day, $block);
                $rows[] = [self::date($day), $book->texts->dayName($day), Blocks::label($block), $l['subject'], $l['content'], $l['task'], $l['due'] === '' ? '' : self::date($l['due']), $l['material'], $l['absent'], $l['notes'], $l['author'], $l['closed'] ? '' : $book->txt('cb_open_short')];
            }
        }
        self::sheet($file, $book->txt('cb_view_lessons'), [$book->txt('cb_col_day'), '', $book->txt('cb_hour'), $book->txt('cb_subject'), $book->txt('cb_content'), $book->txt('cb_task'), $book->txt('cb_due'), $book->txt('cb_material'), $book->txt('cb_col_absent'), $book->txt('cb_col_notes'), $book->txt('cb_entered_by_title'), ''],
            $rows, [12, 12, 9, 13, 55, 40, 14, 30, 32, 45, 24, 10]);
    }

    private static function attendance(Spreadsheet $file, BookContents $book): void
    {
        $rows = [];
        foreach ($book->days() as $day) {
            foreach ($book->blocks($day) as $block) {
                if (isset($book->marks[$day][$block])) {
                    $rows[] = [self::date($day), $book->texts->dayName($day), Blocks::label($block), $book->lessons[$day][$block]['subject'] ?? '',
                        ...array_map(static fn(int $id): string => Marks::show($book->mark($day, $block, $id)), array_keys($book->students))];
                }
            }
        }
        $n = count($book->students);
        $sheet = self::sheet($file, $book->txt('cb_col_mark'), [$book->txt('cb_col_day'), '', $book->txt('cb_hour'), $book->txt('cb_subject'), ...array_values($book->students)],
            $rows, [12, 12, 9, 13, ...array_fill(0, $n, 7)]);
        $sheet->freezePane('E2');
        if ($n === 0 || $rows === []) {
            return;
        }
        $sheet->getStyle([5, 1, 4 + $n, 1])->getAlignment()->setTextRotation(90)->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(130);
        $body = $sheet->getStyle([5, 2, 4 + $n, 1 + count($rows)]);
        $body->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $rules = [];
        foreach (self::COLORS as $mark => [$fill, $color]) {
            $rule = new Conditional();
            $symbol = str_replace('"', '""', Marks::show($mark));
            // EXACT: "E" and "e" differ; behind the symbol may stand minutes
            $rule->setConditionType(Conditional::CONDITION_EXPRESSION)->addCondition('EXACT(LEFT(E2&" ",' . (mb_strlen($symbol) + 1) . '),"' . $symbol . ' ")');
            $rule->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fill);
            $rule->getStyle()->getFill()->getEndColor()->setRGB($fill);
            $rule->getStyle()->getFont()->getColor()->setRGB($color);
            $rules[] = $rule;
        }
        $body->setConditionalStyles($rules);
    }

    private static function changes(Spreadsheet $file, BookContents $book): void
    {
        $rows = array_map(static fn(array $c): array => [self::date($c['day']), $c['blocks'], $c['what'], $c['old'], $c['new'], $c['who'], date('d.m.Y H:i', $c['time'])], $book->changes());
        if ($rows !== []) {
            self::sheet($file, $book->txt('cb_history'), [$book->txt('cb_col_day'), $book->txt('cb_hour'), $book->txt('cb_change'), $book->txt('cb_backup_old'), $book->txt('cb_backup_new'), $book->txt('cb_who'), $book->txt('cb_when')],
                $rows, [12, 14, 36, 36, 36, 26, 18]);
        }
    }

    private static function date(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day);
    }

    /**
     * @param list<string> $head
     * @param list<list<string|int|\DateTimeImmutable>> $rows
     * @param list<int> $widths
     * @param list<string> $above lines above the table
     */
    private static function sheet(Spreadsheet $file, string $title, array $head, array $rows, array $widths, array $above = []): Worksheet
    {
        $sheet = $file->createSheet();
        $sheet->setTitle(mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/u', ' ', $title), 0, 31));
        foreach ($above as $i => $line) {
            $sheet->setCellValueExplicit([1, $i + 1], $line, DataType::TYPE_STRING);
        }
        $first = $above === [] ? 1 : count($above) + 2;
        foreach ([$head, ...$rows] as $r => $row) {
            foreach ($row as $c => $value) {
                $at = [$c + 1, $first + $r];
                if ($value instanceof \DateTimeImmutable) {
                    $sheet->setCellValueExplicit($at, Date::PHPToExcel($value), DataType::TYPE_NUMERIC);
                } elseif ($value !== '') {
                    // always as text: "=…" in a remark must never become a formula
                    $sheet->setCellValueExplicit($at, $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
        }
        $last = $first + count($rows);
        $columns = count($head);
        for ($c = 1; $c <= $columns; $c++) {
            if (array_filter(array_column($rows, $c - 1), static fn(mixed $v): bool => $v instanceof \DateTimeImmutable) !== []) {
                $sheet->getStyle([$c, $first + 1, $c, $last])->getNumberFormat()->setFormatCode('dd.mm.yyyy');
                $sheet->getStyle([$c, $first + 1, $c, $last])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }
        }
        $all = $sheet->getStyle([1, $first, $columns, $last]);
        $all->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('C8C8C8');
        $all->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        $header = $sheet->getStyle([1, $first, $columns, $first]);
        $header->getFont()->setBold(true);
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEAD);
        foreach ($widths as $c => $width) {
            $sheet->getColumnDimensionByColumn($c + 1)->setWidth($width);
        }
        $sheet->freezePane([2, $first + 1]);
        $sheet->setAutoFilter([1, $first, $columns, $last]);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($first, $first);
        return $sheet;
    }
}
