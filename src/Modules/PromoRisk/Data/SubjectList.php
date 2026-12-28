<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SchoolAdministration\Import\Table;

/**
 * The subjects of a conference as a file (user decision 2026-12-16: only
 * the subjects are imported, levels are entered in the matrix): one column
 * "Fach", one subject per row, in the order of the matrix.
 */
final class SubjectList
{
    public const HEADER = 'Fach';

    /** Usual headers of the subject column (normalised). */
    private const NAMES = ['fach', 'faecher', 'fächer', 'subject', 'subjects', 'unterrichtsfach'];

    /**
     * The subjects of a file: the column "Fach" (else the first column; a
     * first row that is no such header counts as a subject), without empty
     * and repeated ones.
     *
     * @return list<string>
     */
    public static function fromTable(Table $table): array
    {
        $column = 0;
        $headerIsSubject = true;
        foreach ($table->header as $i => $h) {
            if (in_array(mb_strtolower(trim((string) $h)), self::NAMES, true)) {
                $column = $i;
                $headerIsSubject = false;
                break;
            }
        }
        $lines = $headerIsSubject ? [(string) ($table->header[0] ?? '')] : [];
        foreach ($table->rows as $row) {
            $lines[] = (string) ($row[$column] ?? '');
        }
        return PrEntry::parseSubjects(implode("\n", $lines));
    }

    /**
     * @param list<string> $subjects
     * @return string bytes of the xlsx file
     */
    public static function build(array $subjects, string $sheetTitle = 'Fächer'): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr($sheetTitle, 0, 31));
        $sheet->setCellValueExplicit([1, 1], self::HEADER, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true);
        $sheet->getColumnDimension('A')->setWidth(40);
        foreach (array_values($subjects) as $i => $subject) {
            $sheet->setCellValueExplicit([1, $i + 2], $subject, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xsa_pr');
        (new Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }
}
