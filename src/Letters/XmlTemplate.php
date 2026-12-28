<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Placeholders like [Betrieb] in the XML of a DOCX/ODT part. Word and
 * Writer often split such a text into several runs; the placeholder is
 * found across the tags and replaced without removing any tag, so the XML
 * always stays well-formed.
 *
 * A part can contain one repeating block [AZUBIS_ANFANG] ... [AZUBIS_ENDE]:
 * in one table row the row is repeated, in one paragraph the text between
 * the markers, else the paragraphs between them (marker-only paragraphs
 * are dropped).
 *
 * A field without a value leaves nothing behind, never its name in brackets;
 * a line that only held such fields is dropped (EmptyLines).
 */
final class XmlTemplate
{
    public const BLOCK_START = 'AZUBIS_ANFANG';
    public const BLOCK_END = 'AZUBIS_ENDE';
    private const MAX_NAME = 80;

    /** @var list<string|array{name: string, tags: string, raw: string}> */
    private array $pre;
    /** @var list<string|array{name: string, tags: string, raw: string}> */
    private array $block = [];
    /** @var list<string|array{name: string, tags: string, raw: string}> */
    private array $post = [];
    private bool $hasBlock = false;

    public function __construct(string $xml, private readonly string $format = 'docx')
    {
        $split = $this->splitBlock($xml);
        if ($split === null) {
            $this->pre = self::compile($xml);
            return;
        }
        [$pre, $block, $post] = $split;
        $this->pre = self::compile($pre);
        $this->block = self::compile($block);
        $this->post = self::compile($post);
        $this->hasBlock = true;
    }

    /**
     * @param callable(string): ?string $letter value of a placeholder for the letter, null if unknown
     * @param list<callable(string): ?string> $items values per repetition (trainees)
     * @param bool $keepUnknown true: brackets that are no field of the letter are ordinary text and stay
     */
    public function render(callable $letter, array $items = [], bool $keepUnknown = false): string
    {
        $out = self::fill($this->pre, $letter, $this->format, $keepUnknown);
        if ($this->hasBlock) {
            foreach ($items as $item) {
                $out .= self::fill($this->block, static fn(string $n) => $item($n) ?? $letter($n), $this->format, $keepUnknown);
            }
            $out .= self::fill($this->post, $letter, $this->format, $keepUnknown);
        }
        return EmptyLines::drop($out, $this->format);
    }

    /**
     * Names of all placeholders in the XML.
     *
     * @return list<string>
     */
    public static function names(string $xml): array
    {
        return array_values(array_unique(array_map(static fn(array $m) => $m['name'], self::scan($xml))));
    }

    /**
     * Finds the placeholders: positions of "[" and after "]" and the tags in between.
     *
     * @return list<array{start: int, end: int, name: string, tags: string}>
     */
    public static function scan(string $xml): array
    {
        $found = [];
        $len = strlen($xml);
        $i = 0;
        $open = null;
        $name = '';
        $tags = '';
        while ($i < $len) {
            $c = $xml[$i];
            if ($c === '<') {
                $close = strpos($xml, '>', $i);
                if ($close === false) {
                    break;
                }
                $tag = substr($xml, $i, $close - $i + 1);
                if ($open !== null) {
                    // a placeholder never spans paragraphs or cells
                    if (preg_match('#^</(w:p|text:p|text:h|w:tc|table:table-cell)>#', $tag)) {
                        $open = null;
                    } else {
                        $tags .= $tag;
                    }
                }
                $i = $close + 1;
                continue;
            }
            if ($c === '[') {
                $open = $i;
                $name = '';
                $tags = '';
            } elseif ($c === ']' && $open !== null) {
                $decoded = trim(html_entity_decode($name, ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if ($decoded !== '') {
                    $found[] = ['start' => $open, 'end' => $i + 1, 'name' => $decoded, 'tags' => $tags];
                }
                $open = null;
            } elseif ($open !== null) {
                $name .= $c;
                if (strlen($name) > self::MAX_NAME) {
                    $open = null;
                }
            }
            $i++;
        }
        return $found;
    }

    /** "[1]" or "[…]" is ordinary text, a field name has a letter. */
    public static function isFieldName(string $name): bool
    {
        return preg_match('/\p{L}/u', $name) === 1;
    }

    /** Placeholder names are compared without case and spaces. */
    public static function key(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $name));
    }

    /**
     * Value for the XML. Line breaks of a cell become ", "; a
     * Placeholders::LINE_BREAK becomes a line break in the letter (the
     * value is always inside a text run: w:t in Word, text:p/span in Writer).
     */
    public static function escape(string $value, string $format = 'docx'): string
    {
        $value = str_replace(["\r\n", "\r", "\n"], ', ', $value);
        $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(
            Placeholders::LINE_BREAK,
            $format === 'odt' ? '<text:line-break/>' : '</w:t><w:br/><w:t xml:space="preserve">',
            $value
        );
    }

    /** @return list<string|array{name: string, tags: string, raw: string}> */
    private static function compile(string $xml): array
    {
        $parts = [];
        $pos = 0;
        foreach (self::scan($xml) as $m) {
            $parts[] = substr($xml, $pos, $m['start'] - $pos);
            $parts[] = ['name' => $m['name'], 'tags' => $m['tags'], 'raw' => substr($xml, $m['start'], $m['end'] - $m['start'])];
            $pos = $m['end'];
        }
        $parts[] = substr($xml, $pos);
        return $parts;
    }

    /** @param list<string|array{name: string, tags: string, raw: string}> $parts */
    private static function fill(array $parts, callable $values, string $format, bool $keepUnknown): string
    {
        $out = '';
        foreach ($parts as $part) {
            if (is_string($part)) {
                $out .= $part;
                continue;
            }
            $key = self::key($part['name']);
            if ($key === self::key(self::BLOCK_START) || $key === self::key(self::BLOCK_END)) {
                $out .= $part['tags'];
                continue;
            }
            $value = $values($part['name']);
            if ($value === null && ($keepUnknown || !self::isFieldName($part['name']))) {
                $out .= $part['raw'];
                continue;
            }
            $out .= (trim((string) $value) === '' ? EmptyLines::MARK : self::escape($value, $format)) . $part['tags'];
        }
        return $out;
    }

    /** @return array{0: string, 1: string, 2: string}|null pre, block, post */
    private function splitBlock(string $xml): ?array
    {
        $start = null;
        $end = null;
        foreach (self::scan($xml) as $m) {
            $key = self::key($m['name']);
            if ($start === null && $key === self::key(self::BLOCK_START)) {
                $start = $m;
            } elseif ($start !== null && $key === self::key(self::BLOCK_END)) {
                $end = $m;
                break;
            }
        }
        if ($start === null || $end === null) {
            return null;
        }
        $odt = $this->format === 'odt';
        $row = $odt ? 'table:table-row' : 'w:tr';
        $para = $odt ? '(?:text:p|text:h)' : 'w:p';

        // same table row: repeat the row
        $rowA = $this->enclosing($xml, $start['start'], $row);
        $rowB = $this->enclosing($xml, $end['start'], $row);
        if ($rowA !== null && $rowA === $rowB) {
            return [substr($xml, 0, $rowA[0]), substr($xml, $rowA[0], $rowA[1] - $rowA[0]), substr($xml, $rowA[1])];
        }

        $paraA = $this->enclosing($xml, $start['start'], $para);
        $paraB = $this->enclosing($xml, $end['start'], $para);
        // same paragraph: repeat the text between the markers
        if ($paraA === null || $paraB === null || $paraA === $paraB) {
            return [
                substr($xml, 0, $start['start']) . $start['tags'],
                substr($xml, $start['end'], $end['start'] - $start['end']),
                $end['tags'] . substr($xml, $end['end']),
            ];
        }
        // paragraphs between the markers; marker-only paragraphs are dropped
        $onlyA = $this->onlyMarker($xml, $paraA);
        $onlyB = $this->onlyMarker($xml, $paraB);
        $from = $onlyA ? $paraA[1] : $paraA[0];
        $to = $onlyB ? $paraB[0] : $paraB[1];
        return [
            substr($xml, 0, $onlyA ? $paraA[0] : $from),
            substr($xml, $from, $to - $from),
            substr($xml, $onlyB ? $paraB[1] : $to),
        ];
    }

    /** @return array{0: int, 1: int}|null start and end offset of the element around the position */
    private function enclosing(string $xml, int $pos, string $tagPattern): ?array
    {
        if (!preg_match_all('#<(' . $tagPattern . ')[\s>/]#', substr($xml, 0, $pos), $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        for ($i = count($m[0]) - 1; $i >= 0; $i--) {
            $open = $m[0][$i][1];
            $tag = $m[1][$i][0];
            $close = strpos($xml, '</' . $tag . '>', $open);
            if ($close !== false && $close > $pos) {
                return [$open, $close + strlen('</' . $tag . '>')];
            }
        }
        return null;
    }

    /** @param array{0: int, 1: int} $range */
    private function onlyMarker(string $xml, array $range): bool
    {
        $text = html_entity_decode(strip_tags(substr($xml, $range[0], $range[1] - $range[0])), ENT_QUOTES | ENT_XML1, 'UTF-8');
        return (bool) preg_match('/^\s*\[\s*(' . self::BLOCK_START . '|' . self::BLOCK_END . ')\s*\]\s*$/iu', $text);
    }
}
