<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Mail merge for DOCX and ODT templates: one letter per recipient, all
 * letters in one document with a page break in between. Header and footer
 * (letterhead) stay once and get the values of the first letter.
 */
final class TemplateMerger
{
    private const DOCX_BREAK = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    private const ODT_BREAK_STYLE = 'XsaPageBreak';

    private string $format;

    public function __construct(private readonly string $bytes, string $fileName)
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'odt'], true)) {
            throw new \InvalidArgumentException('Only DOCX and ODT templates are supported.');
        }
        $this->format = $ext;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Placeholders of the template in order of appearance, with the
     * information whether they are inside the trainee block
     * [AZUBIS_ANFANG] ... [AZUBIS_ENDE]. The block markers are not listed.
     *
     * @return list<array{name: string, key: string, in_block: bool}>
     */
    public function getPlaceholderInfo(): array
    {
        $found = [];
        $this->withZip(function (\ZipArchive $zip) use (&$found): void {
            foreach ($this->parts($zip) as $part) {
                $inBlock = false;
                foreach (XmlTemplate::scan($this->read($zip, $part)) as $m) {
                    $key = XmlTemplate::key($m['name']);
                    if ($key === XmlTemplate::key(XmlTemplate::BLOCK_START)) {
                        $inBlock = true;
                    } elseif ($key === XmlTemplate::key(XmlTemplate::BLOCK_END)) {
                        $inBlock = false;
                    } elseif (!isset($found[$key])) {
                        $found[$key] = ['name' => $m['name'], 'key' => $key, 'in_block' => $inBlock];
                    } elseif ($inBlock) {
                        $found[$key]['in_block'] = true;
                    }
                }
            }
        }, false);
        return array_values($found);
    }

    /**
     * Placeholders and merge fields found in the template (body, header, footer).
     *
     * @return list<string>
     */
    public function getPlaceholders(): array
    {
        $names = [];
        $this->withZip(function (\ZipArchive $zip) use (&$names): void {
            foreach ($this->parts($zip) as $part) {
                $names = [...$names, ...XmlTemplate::names($this->read($zip, $part))];
            }
        }, false);
        return array_values(array_unique($names));
    }

    /**
     * @param list<Letter> $letters
     * @return string bytes of the merged document
     */
    public function merge(array $letters): string
    {
        if ($letters === []) {
            throw new \InvalidArgumentException('No letters.');
        }
        return $this->withZip(function (\ZipArchive $zip) use ($letters): void {
            $main = $this->format === 'docx' ? 'word/document.xml' : 'content.xml';
            foreach ($this->parts($zip) as $part) {
                $xml = $this->read($zip, $part);
                $xml = $part === $main
                    ? $this->mergeBody($xml, $letters)
                    : (new XmlTemplate($xml, $this->format))->render($letters[0]->lookup(...), [], $letters[0]->exactNames);
                if ($this->format === 'docx') {
                    // keep spaces at the start/end of runs after replacing
                    $xml = str_replace('<w:t>', '<w:t xml:space="preserve">', $xml);
                }
                $zip->addFromString($part, $xml);
            }
            if ($this->format === 'docx') {
                $this->removeMailMerge($zip);
            }
        }, true);
    }

    /** @param list<Letter> $letters */
    private function mergeBody(string $xml, array $letters): string
    {
        if ($this->format === 'docx') {
            $open = strpos($xml, '<w:body>');
            $close = strrpos($xml, '</w:body>');
            if ($open === false || $close === false) {
                throw new \RuntimeException('Unexpected DOCX structure.');
            }
            $head = substr($xml, 0, $open + 8);
            $body = substr($xml, $open + 8, $close - $open - 8);
            $tail = substr($xml, $close);
            // the last section properties (page size, header/footer) stay once at the end
            $sect = '';
            $last = strrpos($body, '<w:sectPr');
            if ($last !== false && !str_contains(substr($body, $last), '</w:p>')) {
                $sect = substr($body, $last);
                $body = substr($body, 0, $last);
            }
            $template = new XmlTemplate($body, 'docx');
            $out = [];
            foreach (array_values($letters) as $n => $letter) {
                $out[] = $this->uniqueIds($template->render($letter->lookup(...), $letter->itemLookups(), $letter->exactNames), $n);
            }
            return $head . implode(self::DOCX_BREAK, $out) . $sect . $tail;
        }

        if (!preg_match('#^(.*?<office:text\b[^>]*>)(.*)(</office:text>.*)$#s', $xml, $m)) {
            throw new \RuntimeException('Unexpected ODT structure.');
        }
        [$head, $body, $tail] = [$m[1], $m[2], $m[3]];
        // declarations at the start of the text stay once
        $decls = '';
        while (preg_match('#^\s*(<office:forms\b[^>]*/>|<office:forms\b.*?</office:forms>|<text:([a-z-]+-decls)\b.*?</text:\2>|<text:[a-z-]+-decls\b[^>]*/>)#s', $body, $d)) {
            $decls .= $d[0];
            $body = substr($body, strlen($d[0]));
        }
        $template = new XmlTemplate($body, 'odt');
        $out = [];
        foreach (array_values($letters) as $letter) {
            $out[] = $template->render($letter->lookup(...), $letter->itemLookups(), $letter->exactNames);
        }
        $style = '<style:style style:name="' . self::ODT_BREAK_STYLE . '" style:family="paragraph">'
            . '<style:paragraph-properties fo:break-before="page"/></style:style>';
        if (str_contains($head, '<office:automatic-styles/>')) {
            $head = str_replace('<office:automatic-styles/>', '<office:automatic-styles>' . $style . '</office:automatic-styles>', $head);
        } elseif (str_contains($head, '</office:automatic-styles>')) {
            $head = str_replace('</office:automatic-styles>', $style . '</office:automatic-styles>', $head);
        } else {
            $head = preg_replace('#(<office:body>)#', '<office:automatic-styles>' . $style . '</office:automatic-styles>$1', $head, 1) ?? $head;
        }
        return $head . $decls . implode('<text:p text:style-name="' . self::ODT_BREAK_STYLE . '"/>', $out) . $tail;
    }

    /** Word needs unique drawing ids; bookmarks are dropped in the copies. */
    private function uniqueIds(string $xml, int $n): string
    {
        if ($n === 0) {
            return $xml;
        }
        $xml = (string) preg_replace_callback(
            '#(<wp:docPr\b[^>]*\bid=")(\d+)(")#',
            static fn(array $m) => $m[1] . ((int) $m[2] + $n * 100000) . $m[3],
            $xml
        );
        return (string) preg_replace('#<w:bookmark(Start|End)\b[^>]*/>#', '', $xml);
    }

    /** XML of a part with all fields (merge fields, Writer fields) as [placeholders]. */
    private function read(\ZipArchive $zip, string $part): string
    {
        return FieldConverter::toPlaceholders((string) $zip->getFromName($part), $this->format);
    }

    /**
     * The merged letters are a normal document: without the data source of
     * the Word mail merge, otherwise Word asks for it when opening.
     */
    private function removeMailMerge(\ZipArchive $zip): void
    {
        $settings = $zip->getFromName('word/settings.xml');
        if (is_string($settings) && str_contains($settings, '<w:mailMerge')) {
            $zip->addFromString('word/settings.xml', (string) preg_replace('#<w:mailMerge\b.*?</w:mailMerge>|<w:mailMerge\b[^>]*/>#s', '', $settings));
        }
        $rels = $zip->getFromName('word/_rels/settings.xml.rels');
        if (is_string($rels)) {
            $zip->addFromString(
                'word/_rels/settings.xml.rels',
                (string) preg_replace('#<Relationship\b[^>]*\bType="[^"]*(?:mailMerge|recipientData)[^"]*"[^>]*/>#i', '', $rels)
            );
        }
    }

    /** @return list<string> XML parts with text: body, headers, footers */
    private function parts(\ZipArchive $zip): array
    {
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($this->format === 'docx'
                ? preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name)
                : in_array($name, ['content.xml', 'styles.xml'], true)) {
                $parts[] = $name;
            }
        }
        return $parts;
    }

    /** Opens a copy of the template as ZIP; returns the changed bytes if $write. */
    private function withZip(callable $fn, bool $write): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xsa');
        file_put_contents($tmp, $this->bytes);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new \RuntimeException('The template is not a valid DOCX/ODT file.');
            }
            $fn($zip);
            $zip->close();
            return $write ? (string) file_get_contents($tmp) : '';
        } finally {
            @unlink($tmp);
        }
    }
}
