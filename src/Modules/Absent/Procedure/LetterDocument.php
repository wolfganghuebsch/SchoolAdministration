<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\LetterPreview;
use SchoolAdministration\Letters\TemplateMerger;

/**
 * Fills a copy of a step's Word template with the computed values (by the
 * exact field name), as Word file or as highlighted preview. The template
 * itself is never changed.
 */
final class LetterDocument
{
    /** @param list<array{name: string, value: string}> $rows */
    public static function docx(string $bytes, string $fileName, array $rows): string
    {
        $values = [];
        foreach ($rows as $row) {
            $values[$row['name']] = $row['value'];
        }
        return (new TemplateMerger($bytes, $fileName))->merge([new Letter($values, [], '', true)]);
    }

    /**
     * @param list<array{name: string, value: string}> $rows
     * @param callable(int $index, string $escapedValue): string $render HTML of the value of row $index
     */
    public static function preview(string $bytes, string $fileName, array $rows, callable $render): string
    {
        $marked = [];
        foreach ($rows as $i => $row) {
            $marked[$i] = ['name' => $row['name'], 'value' => LetterPreview::mark($i, $row['value'])];
        }
        return LetterPreview::html(self::docx($bytes, $fileName, $marked), $render);
    }
}
