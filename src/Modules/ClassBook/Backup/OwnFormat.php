<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;

/**
 * The Excel file of the class book in the form of the school (user message
 * 2026-12-27, "wir geben einen standard vor, erlauben es in der
 * administration aber auch, ein spezielles format anzugeben"): an Excel
 * file with placeholders, stored once for the installation. It comes in
 * addition: the standard file with everything is always there too.
 */
final class OwnFormat
{
    /** Module in xsa_letter_template: so "Einstellungen sichern" takes the file along. */
    public const MODULE = 'classbook_xlsx';
    public const SINGLE = ['Klasse', 'Klassenbuch', 'Zeitraum', 'Stand'];
    /** One row per student. The last ones go on to the right: one column per hour or per day. */
    public const STUDENT = ['Nr', 'Name', 'Nachname', 'Vorname', 'Tage anwesend', 'Tage teilweise', 'Fehltage', 'Tage offen', 'Tage entschuldigt', 'Tage mit Attest', 'Tage unentschuldigt', 'Verspätungen', 'Minuten',
        'Anwesend am', 'Teilweise am', 'Offen am', 'Entschuldigt am', 'Mit Attest am', 'Unentschuldigt am', 'Verspätet am', 'Auffällig', 'Zeichen je Stunde', 'Zeichen je Tag'];
    /** One row per hour. */
    public const HOUR = ['Datum', 'Wochentag', 'Stunde', 'Fach', 'Inhalt', 'Aufgabe', 'Aufgabe bis', 'Material', 'Fehlend', 'Bemerkungen', 'Lehrkraft'];
    /** Headings above the marks, one column per hour or per day. */
    public const ACROSS = ['Tage der Stunden', 'Stunden', 'Fächer', 'Tage'];

    private LetterTemplateRepository $store;
    private ResourceFiles $files;

    public function __construct(\ilDBInterface $db, \ILIAS\ResourceStorage\Services $irss)
    {
        $this->store = new LetterTemplateRepository($db, self::MODULE);
        $this->files = new ResourceFiles($irss);
    }

    /** @return array{title: string, rid: string, name: string}|null */
    public function get(): ?array
    {
        $row = $this->store->get($this->store->defaultId());
        return $row !== null && $this->files->exists($row['rid']) ? ['title' => $row['title'], 'rid' => $row['rid'], 'name' => $row['file_name']] : null;
    }

    public function set(string $title, string $rid, int $userId): void
    {
        $this->remove();
        $this->store->add(mb_substr($title, 0, 100), $rid, $this->files->getFileName($rid), $userId);
    }

    public function remove(): void
    {
        foreach ($this->store->getAll() as $row) {
            $this->files->remove($row['rid']);
            $this->store->delete($row['id']);
        }
    }

    /** @return list<string> */
    public static function known(): array
    {
        return array_map(SheetFiller::key(...), [...self::SINGLE, ...self::STUDENT, ...self::HOUR, ...self::ACROSS]);
    }

    /** The filled file, null without a format of the school. */
    public function bytes(BookContents $book): ?string
    {
        $format = $this->get();
        return $format === null ? null : self::fill($this->files->getContent($format['rid']), $book);
    }

    private static function fill(string $template, BookContents $book): string
    {
        $statistics = $book->statistics();
        $columns = [];
        $days = [];
        foreach ($book->days() as $day) {
            foreach ($book->blocks($day) as $block) {
                if (isset($book->marks[$day][$block])) {
                    $columns[] = [$day, $block];
                    $days[$day] = true;
                }
            }
        }
        $days = array_map('strval', array_keys($days));
        $values = [
            'Klasse' => $book->class, 'Klassenbuch' => $book->title(), 'Zeitraum' => $book->period(), 'Stand' => date('d.m.Y H:i'),
            'Tage der Stunden' => array_map(static fn(array $c): string => date('d.m.', (int) strtotime($c[0])), $columns),
            'Stunden' => array_map(static fn(array $c): string => Blocks::label($c[1]), $columns),
            'Fächer' => array_map(static fn(array $c): string => $book->lessons[$c[0]][$c[1]]['subject'] ?? '', $columns),
            'Tage' => array_map(static fn(string $d): string => date('d.m.', (int) strtotime($d)), $days),
        ];
        $students = [];
        foreach ($book->students as $id => $name) {
            $s = $statistics[$id];
            $c = $s['counts'];
            $dates = array_column($s['lines'], 1, 2);
            [$last, $first] = array_pad(explode(', ', $name, 2), 2, '');
            $students[] = [
                'Nr' => count($students) + 1, 'Name' => $name, 'Nachname' => $last, 'Vorname' => $first,
                'Tage anwesend' => $c['x'], 'Tage teilweise' => $c['partly'], 'Fehltage' => $s['absent'], 'Tage offen' => $c[Marks::OPEN], 'Tage entschuldigt' => $c[Marks::EXCUSED],
                'Tage mit Attest' => $c[Marks::CERTIFICATE], 'Tage unentschuldigt' => $c[Marks::UNEXCUSED], 'Verspätungen' => $c[Marks::LATE], 'Minuten' => $c['minutes'],
                'Anwesend am' => $dates[Marks::PRESENT] ?? '', 'Teilweise am' => $dates['partly'] ?? '', 'Offen am' => $dates[Marks::OPEN] ?? '', 'Entschuldigt am' => $dates['excused'] ?? '', 'Mit Attest am' => $dates[Marks::CERTIFICATE] ?? '',
                'Unentschuldigt am' => $dates[Marks::UNEXCUSED] ?? '', 'Verspätet am' => $dates[Marks::LATE] ?? '', 'Auffällig' => $s['striking'],
                'Zeichen je Stunde' => array_map(static fn(array $c): string => Marks::show($book->mark($c[0], $c[1], $id)), $columns),
                'Zeichen je Tag' => array_map(static fn(string $day): string => self::day($book, $day, $id), $days),
            ];
        }
        $hours = [];
        foreach ($book->days() as $day) {
            foreach ($book->blocks($day) as $block) {
                $l = $book->lesson($day, $block);
                $hours[] = ['Datum' => new \DateTimeImmutable($day), 'Wochentag' => $book->texts->dayName($day), 'Stunde' => Blocks::label($block), 'Fach' => $l['subject'], 'Inhalt' => $l['content'], 'Aufgabe' => $l['task'],
                    'Aufgabe bis' => $l['due'] === '' ? '' : new \DateTimeImmutable($l['due']), 'Material' => $l['material'], 'Fehlend' => $l['absent'], 'Bemerkungen' => $l['notes'], 'Lehrkraft' => $l['author']];
            }
        }
        return SheetFiller::fill($template, $values, [$students, $hours], [self::STUDENT, self::HOUR]);
    }

    /** One mark for a whole day, as in the statistics; a day missed in part is "½", only late counts as there. */
    private static function day(BookContents $book, string $day, int $studentId): string
    {
        $marks = [];
        foreach ($book->marks[$day] ?? [] as $students) {
            $marks[] = $students[$studentId]['mark'] ?? '';
        }
        $kind = Statistics::day($marks);
        return match (true) {
            $kind === 'partly' => '½',
            $kind === Marks::PRESENT && in_array(Marks::LATE, $marks, true) => Marks::show(Marks::LATE),
            default => Marks::show($kind),
        };
    }

    /** A file with every placeholder, to begin with. */
    public static function sample(): string
    {
        $file = new Spreadsheet();
        $file->removeSheetByIndex(0);
        $bracket = static fn(string $n): string => '[' . $n . ']';
        $sheets = [
            'Übersicht' => [['Klassenbuch [Klasse], [Zeitraum]'], ['Stand: [Stand]'], [], array_slice(self::STUDENT, 0, -2), array_map($bracket, array_slice(self::STUDENT, 0, -2))],
            'Tage' => [['Anwesenheit [Klasse]'], [], ['Name', '[Tage]'], ['[Name]', '[Zeichen je Tag]']],
            'Stunden' => [['Anwesenheit [Klasse]'], [], ['', '[Tage der Stunden]'], ['', '[Stunden]'], ['Name', '[Fächer]'], ['[Name]', '[Zeichen je Stunde]']],
            'Unterricht' => [['Unterricht [Klasse]'], [], self::HOUR, array_map($bracket, self::HOUR)],
        ];
        foreach ($sheets as $title => $rows) {
            $sheet = $file->createSheet();
            $sheet->setTitle($title);
            foreach ($rows as $r => $row) {
                foreach ($row as $c => $value) {
                    $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING);
                }
            }
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $sheet->getColumnDimension('A')->setWidth($title === 'Tage' || $title === 'Stunden' ? 28 : 12);
            if ($title === 'Unterricht' || $title === 'Übersicht') {
                $head = count($rows) - 1;
                $sheet->getStyle([1, $head, count($rows[$head - 1]), $head])->getFont()->setBold(true);
                for ($c = 2; $c <= count($rows[$head - 1]); $c++) {
                    $sheet->getColumnDimensionByColumn($c)->setWidth($title === 'Unterricht' && $c === 5 ? 50 : 18);
                }
                $sheet->getStyle([1, $head + 1, count($rows[$head - 1]), $head + 1])->getAlignment()->setWrapText(true)->setVertical('top');
            }
        }
        $file->setActiveSheetIndex(0);
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_of');
        try {
            (new Xlsx($file))->save($tmp);
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
            $file->disconnectWorksheets();
        }
    }
}
