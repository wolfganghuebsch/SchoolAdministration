<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Lines of a letter that only held fields without a value are dropped, so
 * an address has no gap (user decision 2026-12-27: a field without a value
 * is empty). A line is a paragraph or a part of it between line breaks.
 *
 * A line stays (just empty) where dropping it could break the layout: with
 * other text, a picture, a tab or a rule, as the only paragraph of a cell,
 * and in a table row with several cells unless it is the first cell with
 * text (the address): in the others the lines often belong to the lines
 * beside them (label and value, subject and cross).
 *
 * In the address field of a letterhead the height stays: the empty lines go
 * below the address, so the date line does not move up under the box with
 * the school's address, which stands at a fixed place.
 */
final class EmptyLines
{
    /** Stands in the filled XML where a field had no value. */
    public const MARK = "\u{E010}";
    private const BOOKMARK = '#<(?:w:bookmark(?:Start|End)|text:bookmark(?:-start|-end)?)\b[^>]*/>#';
    /** Anything visible that is no text, or that must not get lost. */
    private const KEEP = '#<(?:w:drawing|w:pict|w:object|w:sym|w:tab/|w:tab |w:sectPr|w:pBdr|w:fldChar|w:sdt|w:footnoteReference|w:commentR|mc:AlternateContent|w:br [^>]*w:type="(?:page|column)"|draw:|text:tab|text:note|office:annotation)#';

    public static function drop(string $xml, string $format = 'docx'): string
    {
        if (!str_contains($xml, self::MARK)) {
            return $xml;
        }
        $odt = $format === 'odt';
        $para = $odt ? '(?:text:p|text:h)' : 'w:p';
        $paragraphs = self::ranges($xml, $para);
        $cells = self::ranges($xml, $odt ? 'table:table-cell' : 'w:tc');
        $rows = self::ranges($xml, $odt ? 'table:table-row' : 'w:tr');
        usort($paragraphs, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $out = '';
        $pos = 0;
        /** @var array<int, string> $spare end of an address => the empty lines that go there */
        $spare = [];
        foreach ($paragraphs as $i => [$start, $end]) {
            // a paragraph around a text box: only the ones inside are looked at
            if ($start < $pos || (isset($paragraphs[$i + 1]) && $paragraphs[$i + 1][0] < $end)) {
                continue;
            }
            $p = substr($xml, $start, $end - $start);
            if (!str_contains($p, self::MARK) || !self::mayDrop($xml, $start, $cells, $rows)) {
                continue;
            }
            $out .= self::copy($xml, $pos, $start, $spare);
            $pos = $end;
            $address = self::around($cells, $start) === null ? self::addressEnd($xml, $paragraphs, $i) : null;
            $lines = self::withoutEmptyLines($p, $odt, $address !== null);
            if ($lines !== null) {
                $out .= $lines;
                if ($end === $address) {
                    $out .= $spare[$end] ?? '';
                    unset($spare[$end]);
                }
                continue;
            }
            if ($address === $end) {
                $out .= $p . ($spare[$end] ?? '');
                unset($spare[$end]);
                continue;
            }
            if ($address !== null) {
                $spare[$address] = ($spare[$address] ?? '') . $p;
                continue;
            }
            // a cell, text box, header … needs one paragraph
            $before = (string) preg_replace(self::BOOKMARK, '', substr($out, -2000));
            $after = (string) preg_replace(self::BOOKMARK, '', substr($xml, $end, 2000));
            $neighbour = preg_match('#</' . $para . '>\s*$#', $before) || preg_match('#^\s*<' . $para . '[\s>]#', $after);
            if ($neighbour) {
                preg_match_all(self::BOOKMARK, $p, $m);
                $out .= $odt ? '' : implode('', $m[0]);
            } else {
                $out .= $p;
            }
        }
        return str_replace(self::MARK, '', $out . self::copy($xml, $pos, strlen($xml), $spare));
    }

    /**
     * The part from $from to $to, with the spare lines at their places.
     *
     * @param array<int, string> $spare
     */
    private static function copy(string $xml, int $from, int $to, array &$spare): string
    {
        $out = '';
        ksort($spare);
        foreach ($spare as $at => $lines) {
            if ($at > $to) {
                break;
            }
            $out .= substr($xml, $from, $at - $from) . $lines;
            $from = $at;
            unset($spare[$at]);
        }
        return $out . substr($xml, $from, $to - $from);
    }

    /**
     * Where the address ends that this line belongs to; null if it is no
     * address field: lines with text, then at least two empty ones.
     *
     * @param list<array{0: int, 1: int}> $paragraphs sorted by start
     */
    private static function addressEnd(string $xml, array $paragraphs, int $i): ?int
    {
        $end = $paragraphs[$i][1];
        $last = $end;
        $empty = 0;
        for ($n = $i + 1; $n < count($paragraphs) && $empty < 2; $n++) {
            [$from, $to] = $paragraphs[$n];
            if ($from < $last) {
                continue; // inside a text box of the paragraph before
            }
            if (trim(strip_tags(substr($xml, $last, $from - $last), ['w:tbl', 'table:table'])) !== '') {
                return null;
            }
            $p = substr($xml, $from, $to - $from);
            if (self::text($p) !== '' || str_contains($p, self::MARK)) {
                if ($empty > 0) {
                    return null;
                }
                $end = $to;
            } else {
                $empty++;
            }
            $last = $to;
        }
        return $empty === 2 ? $end : null;
    }

    /** The paragraph without its empty lines (with $keepHeight they go to its end), null if nothing is left. */
    private static function withoutEmptyLines(string $p, bool $odt, bool $keepHeight = false): ?string
    {
        $break = $odt ? '#(<text:line-break\s*/>)#' : '#(<w:br(?:\s+w:type="textWrapping"|\s+w:clear="[^"]*")*\s*/>|<w:cr\s*/>)#';
        $parts = preg_split($break, $p, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$p];
        // tab stops of the paragraph are no tabs
        $parts[0] = (string) $parts[0];
        $kept = 0;
        $dropped = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            $line = (string) preg_replace('#<w:pPr>.*?</w:pPr>#s', '', $parts[$i], 1);
            $keep = preg_match(self::KEEP, $line) || ($i === 0 && preg_match('#<w:(?:pBdr|sectPr)\b#', $parts[0]));
            if (!$keep && str_contains($line, self::MARK) && self::text($line) === '') {
                $dropped[] = $i;
            } else {
                $kept++;
            }
        }
        if ($kept === 0) {
            return null;
        }
        foreach ($dropped as $i) {
            // the line break after the line, for the last line the one before it
            for ($b = $i + 1; $b < count($parts) && $parts[$b] === ''; $b += 2);
            for ($a = $i - 1; $b >= count($parts) && $a > 0 && $parts[$a] === ''; $a -= 2);
            $at = $b < count($parts) ? $b : $a;
            if ($at > 0) {
                $parts[$at] = '';
            }
        }
        $lines = implode('', $parts);
        if ($keepHeight && $dropped !== []) {
            $tag = $odt ? '</text:' : '</w:p>';
            $break = str_repeat($odt ? '<text:line-break/>' : '<w:r><w:br/></w:r>', count($dropped));
            $lines = substr_replace($lines, $break, (int) strrpos($lines, $tag), 0);
        }
        return $lines;
    }

    /**
     * @param list<array{0: int, 1: int}> $cells
     * @param list<array{0: int, 1: int}> $rows
     */
    private static function mayDrop(string $xml, int $pos, array $cells, array $rows): bool
    {
        $cell = self::around($cells, $pos);
        $row = $cell === null ? null : self::around($rows, $cell[0]);
        if ($cell === null || $row === null) {
            return true;
        }
        $texts = [];
        foreach ($cells as $c) {
            if (self::around($rows, $c[0]) === $row) {
                $texts[$c[0]] = self::text(substr($xml, $c[0], $c[1] - $c[0]));
            }
        }
        if (count($texts) === 1) {
            return true;
        }
        foreach ($texts as $start => $text) {
            if ($start < $cell[0] && $text !== '') {
                return false;
            }
        }
        // a column of crosses is no address
        return preg_match('/\p{L}{3}/u', $texts[$cell[0]]) === 1;
    }

    private static function text(string $xml): string
    {
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        return (string) preg_replace('/[\s\x{00A0}' . self::MARK . ']+/u', '', $text);
    }

    /**
     * The innermost range around the position.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @return array{0: int, 1: int}|null
     */
    private static function around(array $ranges, int $pos): ?array
    {
        $best = null;
        foreach ($ranges as $r) {
            if ($r[0] <= $pos && $pos < $r[1] && ($best === null || $r[0] > $best[0])) {
                $best = $r;
            }
        }
        return $best;
    }

    /** @return list<array{0: int, 1: int}> start and end of every element, also nested ones, sorted by start */
    private static function ranges(string $xml, string $tag): array
    {
        preg_match_all('#<' . $tag . '(?:\s[^<>]*)?(?<!/)>|</' . $tag . '>#', $xml, $m, PREG_OFFSET_CAPTURE);
        $open = [];
        $ranges = [];
        foreach ($m[0] as [$found, $at]) {
            if ($found[1] !== '/') {
                $open[] = $at;
            } elseif ($open !== []) {
                $ranges[] = [array_pop($open), $at + strlen($found)];
            }
        }
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        return $ranges;
    }
}
