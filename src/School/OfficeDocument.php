<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * The open changes for the secretary as a Word file (Schüler*innen ›
 * Fürs Sekretariat): a title, one line below it, then per student a
 * heading and a table (field | in the school computer | new). Plain
 * WordprocessingML, no template; the PDF is made from it by LibreOffice.
 */
final class OfficeDocument
{
    /**
     * The class of all students of the document for its title, '' if they differ or one has none.
     *
     * @param list<string> $classes class of every student
     */
    public static function commonClass(array $classes): string
    {
        $classes = array_values(array_unique($classes));
        return count($classes) === 1 ? $classes[0] : '';
    }

    /**
     * @param list<string>                                                $header  the three column titles
     * @param list<array{heading: string, rows: list<array{0: string, 1: string, 2: string}>}> $sections
     */
    public static function docx(string $title, string $subtitle, array $header, array $sections): string
    {
        $body = self::paragraph($title, true, 32) . self::paragraph($subtitle, false, 20);
        foreach ($sections as $section) {
            $body .= self::paragraph($section['heading'], true, 24);
            $body .= self::table($header, $section['rows']);
        }
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . $body
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="709" w:footer="709" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';
        $path = (string) tempnam(sys_get_temp_dir(), 'xsa');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>');
        $zip->addFromString('word/document.xml', $document);
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);
        return $bytes;
    }

    private static function paragraph(string $text, bool $bold, int $size): string
    {
        return '<w:p><w:pPr><w:spacing w:before="160" w:after="80"/></w:pPr>' . self::run($text, $bold, $size) . '</w:p>';
    }

    private static function run(string $text, bool $bold, int $size): string
    {
        return '<w:r><w:rPr>' . ($bold ? '<w:b/>' : '') . '<w:sz w:val="' . $size . '"/></w:rPr>'
            . '<w:t xml:space="preserve">' . htmlspecialchars(str_replace(["\r\n", "\r", "\n"], ', ', $text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</w:t></w:r>';
    }

    /**
     * @param list<string>                              $header
     * @param list<array{0: string, 1: string, 2: string}> $rows
     */
    private static function table(array $header, array $rows): string
    {
        $border = '<w:top w:val="single" w:sz="4" w:space="0" w:color="808080"/><w:left w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="808080"/><w:right w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="808080"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="808080"/>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>' . $border . '</w:tblBorders></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="2800"/><w:gridCol w:w="3400"/><w:gridCol w:w="3400"/></w:tblGrid>';
        $xml .= self::row($header, true);
        foreach ($rows as $row) {
            $xml .= self::row($row, false);
        }
        return $xml . '</w:tbl>';
    }

    /** @param list<string> $cells */
    private static function row(array $cells, bool $bold): string
    {
        $xml = '<w:tr>';
        foreach ($cells as $cell) {
            $xml .= '<w:tc><w:p>' . self::run((string) $cell, $bold, 20) . '</w:p></w:tc>';
        }
        return $xml . '</w:tr>';
    }
}
