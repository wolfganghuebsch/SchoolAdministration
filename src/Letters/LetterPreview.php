<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Readable preview of a filled DOCX letter as HTML: the text of headers,
 * body (paragraphs, table rows) and footers, without layout. Values that
 * were filled in with mark() are shown highlighted by a callback, so the
 * reader sees which part of the letter comes from where.
 */
final class LetterPreview
{
    private const START = "\u{E000}";
    private const MID = "\u{E001}";
    private const END = "\u{E002}";
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** A value wrapped in invisible markers with its number. */
    public static function mark(int $index, string $value): string
    {
        return self::START . $index . self::MID . $value . self::END;
    }

    /**
     * @param string $docx a document filled with mark()ed values
     * @param callable(int $index, string $escapedValue): string $render HTML of a marked value
     */
    public static function html(string $docx, callable $render): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_prev');
        file_put_contents($tmp, $docx);
        $zip = new \ZipArchive();
        $parts = ['head' => [], 'body' => [], 'foot' => []];
        try {
            if ($zip->open($tmp) !== true) {
                return '';
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/(header\d*|document|footer\d*)\.xml$#', $name, $m)) {
                    $kind = str_starts_with($m[1], 'header') ? 'head' : (str_starts_with($m[1], 'footer') ? 'foot' : 'body');
                    $parts[$kind][$name] = self::blocks((string) $zip->getFromName($name));
                }
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        $html = '';
        foreach (['head', 'body', 'foot'] as $kind) {
            ksort($parts[$kind], SORT_NATURAL);
            foreach ($parts[$kind] as $blocks) {
                $inner = self::paragraphs($blocks, $render);
                if ($inner === '') {
                    continue;
                }
                $html .= $kind === 'body' ? $inner : '<div class="small text-muted">' . $inner . '</div><hr/>';
            }
        }
        return $html;
    }

    /** @param list<string> $blocks */
    private static function paragraphs(array $blocks, callable $render): string
    {
        $html = '';
        $empty = 0;
        foreach ($blocks as $text) {
            // a line that only holds empty fields is dropped in the letter (EmptyLines), so here too
            $withoutEmpty = (string) preg_replace('/' . self::START . '\d+' . self::MID . '\s*' . self::END . '/u', '', $text);
            if ($withoutEmpty !== $text && trim($withoutEmpty) === '') {
                continue;
            }
            if (trim($text) === '') {
                // several empty lines in a row show as one
                if ($empty++ === 0 && $html !== '') {
                    $html .= '<p>&nbsp;</p>';
                }
                continue;
            }
            $empty = 0;
            $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $escaped = (string) preg_replace_callback(
                '/' . self::START . '(\d+)' . self::MID . '(.*?)' . self::END . '/su',
                static fn(array $m): string => $render((int) $m[1], $m[2]),
                $escaped
            );
            $html .= '<p>' . nl2br($escaped) . '</p>';
        }
        return $html;
    }

    /** @return list<string> text of the paragraphs and table rows in order */
    private static function blocks(string $xml): array
    {
        $dom = new \DOMDocument();
        if ($xml === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
            return [];
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        $xp->registerNamespace('mc', self::MC);
        $root = $xp->query('//w:body')->item(0) ?? $dom->documentElement;
        $blocks = [];
        self::walk($root, $xp, $blocks);
        return $blocks;
    }

    /** @param list<string> $blocks */
    private static function walk(\DOMNode $node, \DOMXPath $xp, array &$blocks): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement || $child->namespaceURI === self::MC && $child->localName === 'Fallback') {
                continue;
            }
            if ($child->namespaceURI === self::W && $child->localName === 'p') {
                $blocks[] = self::text($child, $xp);
            } elseif ($child->namespaceURI === self::W && $child->localName === 'tr') {
                $cells = [];
                foreach ($xp->query('w:tc', $child) as $cell) {
                    $texts = [];
                    foreach ($xp->query('.//w:p', $cell) as $p) {
                        $t = trim(self::text($p, $xp));
                        if ($t !== '') {
                            $texts[] = $t;
                        }
                    }
                    if ($texts !== []) {
                        $cells[] = implode("\n", $texts);
                    }
                }
                $blocks[] = implode('   ·   ', $cells);
            } else {
                self::walk($child, $xp, $blocks);
            }
        }
    }

    private static function text(\DOMElement $p, \DOMXPath $xp): string
    {
        $text = '';
        // paragraphs inside a text box (letterhead) each start a new line instead of running together
        foreach ($xp->query('.//w:t | .//w:tab | .//w:br | .//w:cr | .//w:p', $p) as $n) {
            if ($xp->query('ancestor::mc:Fallback', $n)->length > 0) {
                continue;
            }
            $text .= match ($n->localName) {
                't' => $n->textContent,
                'tab' => '    ',
                'p' => $text !== '' && !str_ends_with($text, "\n") ? "\n" : '',
                default => "\n",
            };
        }
        return $text;
    }
}
