<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Turns the fields of a letter template into placeholders in square
 * brackets, so that one mechanism finds and fills them all:
 * - Word merge fields (MERGEFIELD) as simple fields (w:fldSimple) and as
 *   complex fields (w:fldChar begin/separate/end, the instruction may be
 *   split over several runs), also in tables, headers, footers and text
 *   boxes. The field becomes one run with the formatting of the field
 *   result, so the letter shows the value formatted like the field and
 *   no field code is left.
 * - Writer user fields, database fields and placeholders.
 * Fields inside other fields (e.g. IF) are left unchanged.
 */
final class FieldConverter
{
    public static function toPlaceholders(string $xml, string $format): string
    {
        return $format === 'odt' ? self::odt($xml) : self::docxComplex(self::docxSimple(self::expandEmptyText($xml)));
    }

    /**
     * "<w:t/>" → "<w:t></w:t>": an empty text written in short form (e.g. by
     * PHP DOM) must not be read as the start of a text that ends only in a
     * later run (that would hide the next field).
     */
    public static function expandEmptyText(string $xml): string
    {
        return (string) preg_replace('#<w:(t|instrText)((?:\s[^>]*?)?)\s*/>#', '<w:$1$2></w:$1>', $xml);
    }

    /** Name of a merge field from its instruction, e.g. ` MERGEFIELD "Betrieb" \* MERGEFORMAT `. */
    public static function mergeFieldName(string $instruction): ?string
    {
        $instruction = html_entity_decode($instruction, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if (!preg_match('/^\s*MERGEFIELD\s+(?:"([^"]+)"|([^\s\\\\]+))/iu', $instruction, $m)) {
            return null;
        }
        return self::cleanName(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));
    }

    private static function docxSimple(string $xml): string
    {
        return (string) preg_replace_callback(
            '#<w:fldSimple\b([^>]*?)(?:/>|>(.*?)</w:fldSimple>)#s',
            static function (array $m): string {
                if (!preg_match('#\bw:instr="([^"]*)"#', $m[1], $i)) {
                    return $m[0];
                }
                $name = self::mergeFieldName($i[1]);
                if ($name === null) {
                    return $m[0];
                }
                return self::docxRun(self::firstRunProperties($m[2] ?? ''), $name);
            },
            $xml
        );
    }

    private static function docxComplex(string $xml): string
    {
        if (!preg_match_all('#<w:fldChar\b[^>]*\bw:fldCharType="(begin|separate|end)"[^>]*?(?:/>|>.*?</w:fldChar>)#s', $xml, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $xml;
        }
        $stack = [];
        $fields = [];
        foreach ($hits as $hit) {
            $type = $hit[1][0];
            $start = $hit[0][1];
            $end = $start + strlen($hit[0][0]);
            if ($type === 'begin') {
                if ($stack !== []) {
                    $stack[count($stack) - 1]['nested'] = true;
                }
                $stack[] = ['begin' => $start, 'code' => $end, 'separate' => null, 'result' => null, 'nested' => false];
            } elseif ($stack === []) {
                continue;
            } elseif ($type === 'separate') {
                $top = count($stack) - 1;
                if ($stack[$top]['separate'] === null) {
                    $stack[$top]['separate'] = $start;
                    $stack[$top]['result'] = $end;
                }
            } else {
                $field = array_pop($stack);
                // only fields that are not inside or around other fields
                if ($stack === [] && !$field['nested']) {
                    $fields[] = $field + ['end' => $start, 'after' => $end];
                }
            }
        }
        foreach (array_reverse($fields) as $f) {
            $code = substr($xml, $f['code'], ($f['separate'] ?? $f['end']) - $f['code']);
            preg_match_all('#<w:instrText\b[^>]*>(.*?)</w:instrText>#s', $code, $parts);
            $name = self::mergeFieldName(implode('', $parts[1]));
            if ($name === null) {
                continue;
            }
            $from = self::runStart($xml, $f['begin']);
            $to = strpos($xml, '</w:r>', $f['after']);
            if ($from === null || $to === false) {
                continue;
            }
            $to += strlen('</w:r>');
            $region = substr($xml, $from, $to - $from);
            // the field must stay inside one paragraph
            if (preg_match('#<w:p[\s>]|</w:p>#', $region)) {
                continue;
            }
            $result = $f['result'] !== null ? substr($xml, $f['result'], $f['end'] - $f['result']) : '';
            $props = self::firstRunProperties($result);
            if ($props === '' && preg_match('#^<w:r\b[^>]*>\s*(<w:rPr>.*?</w:rPr>|<w:rPr/>)#s', $region, $p)) {
                $props = $p[1];
            }
            $xml = substr($xml, 0, $from) . self::docxRun($props, $name) . substr($xml, $to);
        }
        return $xml;
    }

    /** Offset of the run (w:r) that contains the position. */
    private static function runStart(string $xml, int $pos): ?int
    {
        $before = substr($xml, 0, $pos);
        $best = null;
        foreach (['<w:r>', '<w:r '] as $needle) {
            $found = strrpos($before, $needle);
            if ($found !== false && ($best === null || $found > $best)) {
                $best = $found;
            }
        }
        return $best;
    }

    private static function firstRunProperties(string $xml): string
    {
        return preg_match('#<w:r(?:\s[^>]*)?>\s*(<w:rPr>.*?</w:rPr>)#s', $xml, $m) ? $m[1] : '';
    }

    private static function docxRun(string $props, string $name): string
    {
        return '<w:r>' . $props . '<w:t xml:space="preserve">[' . XmlTemplate::escape($name) . ']</w:t></w:r>';
    }

    private static function odt(string $xml): string
    {
        $patterns = [
            '#<text:user-field-(?:get|input)\b[^>]*?\btext:name="([^"]*)"[^>]*?(?:/>|>.*?</text:user-field-(?:get|input)>)#s',
            '#<text:database-display\b[^>]*?\btext:column-name="([^"]*)"[^>]*?(?:/>|>.*?</text:database-display>)#s',
            '#<text:placeholder\b[^>]*>(.*?)</text:placeholder>#s',
        ];
        foreach ($patterns as $pattern) {
            $xml = (string) preg_replace_callback($pattern, static function (array $m): string {
                $name = self::cleanName(trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8'), "<>«» \t\n\r"));
                return $name === null ? $m[0] : '[' . XmlTemplate::escape($name) . ']';
            }, $xml);
        }
        return $xml;
    }

    private static function cleanName(string $name): ?string
    {
        $name = trim($name);
        return $name === '' || strpbrk($name, '[]<>') !== false || mb_strlen($name) > 80 ? null : $name;
    }
}
