<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Lists the merge fields of a Word template (.docx) in document order:
 * name, full instruction (with switches) and whether Word stored a result
 * for it. Reads only; the template is never changed. Form fields
 * (FORMDROPDOWN, FORMCHECKBOX, FORMTEXT) and other field types are left out.
 */
final class TemplateFieldScanner
{
    /**
     * @return list<array{name: string, instruction: string, hasResult: bool}>
     */
    public static function scan(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xsa_scan');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $fields = [];
        try {
            if ($zip->open($tmp) !== true) {
                return [];
            }
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/(header\d*|document|footer\d*)\.xml$#', $name)) {
                    $parts[] = $name;
                }
            }
            // headers first, then the body, then footers (reading order of a letter)
            usort($parts, static fn(string $a, string $b): int => self::rank($a) <=> self::rank($b) ?: strnatcmp($a, $b));
            foreach ($parts as $part) {
                array_push($fields, ...self::scanXml((string) $zip->getFromName($part)));
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        return $fields;
    }

    /**
     * @return list<array{name: string, instruction: string, hasResult: bool}>
     */
    public static function scanXml(string $xml): array
    {
        $xml = FieldConverter::expandEmptyText($xml);
        $fields = [];
        // simple fields
        $simple = [];
        if (preg_match_all('#<w:fldSimple\b[^>]*w:instr="([^"]*)"[^>]*?(/>|>(.*?)</w:fldSimple>)#s', $xml, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $match) {
                $simple[$match[0][1]] = [html_entity_decode($match[1][0], ENT_QUOTES | ENT_XML1, 'UTF-8'), isset($match[3]) && str_contains($match[3][0], '<w:t')];
            }
        }
        // complex fields: begin, instruction, separate (result), end; fields may nest
        $stack = [];
        $complex = [];
        preg_match_all('#<w:fldChar\b[^>]*w:fldCharType="(begin|separate|end)"[^>]*/?>|<w:instrText\b[^>]*>(.*?)</w:instrText>|<w:t\b[^>]*>(.*?)</w:t>#s', $xml, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tokens as $token) {
            $type = $token[1][0] ?? '';
            if ($type === 'begin') {
                $stack[] = ['offset' => $token[0][1], 'instruction' => '', 'separated' => false, 'result' => false];
            } elseif ($type === 'separate') {
                if ($stack !== []) {
                    $stack[count($stack) - 1]['separated'] = true;
                }
            } elseif ($type === 'end') {
                $field = array_pop($stack);
                if ($field !== null) {
                    $complex[$field['offset']] = [html_entity_decode($field['instruction'], ENT_QUOTES | ENT_XML1, 'UTF-8'), $field['result']];
                    // a result of an inner field is also a result of the outer one
                    if ($stack !== [] && $field['result'] && $stack[count($stack) - 1]['separated']) {
                        $stack[count($stack) - 1]['result'] = true;
                    }
                }
            } elseif (isset($token[2]) && $token[2][1] >= 0 && $stack !== []) {
                $top = count($stack) - 1;
                if (!$stack[$top]['separated']) {
                    $stack[$top]['instruction'] .= $token[2][0];
                }
            } elseif (isset($token[3]) && $token[3][1] >= 0 && $stack !== []) {
                $top = count($stack) - 1;
                if ($stack[$top]['separated'] && trim($token[3][0]) !== '') {
                    $stack[$top]['result'] = true;
                }
            }
        }
        $all = $simple + $complex;
        ksort($all);
        foreach ($all as [$instruction, $hasResult]) {
            $name = FieldConverter::mergeFieldName($instruction);
            if ($name !== null) {
                $fields[] = ['name' => $name, 'instruction' => trim(preg_replace('/\s+/u', ' ', $instruction) ?? ''), 'hasResult' => $hasResult];
            }
        }
        return $fields;
    }

    private static function rank(string $part): int
    {
        return str_contains($part, 'header') ? 0 : (str_contains($part, 'document') ? 1 : 2);
    }
}
