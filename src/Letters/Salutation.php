<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * The salutation line of a letter («Anrede_2») from a text block such as
 * "Sehr geehrter Herr {Nachname}". Never half a salutation: if the name
 * is missing, the fallback ("Sehr geehrte Erziehungsberechtigte" / "Sehr
 * geehrte Damen und Herren") is used. If the template has its own name
 * field right behind the salutation, the name is left out here so that it
 * does not stand twice.
 */
final class Salutation
{
    private const PLACEHOLDERS = ['{Vorname}', '{Nachname}'];

    /** @param string $kind male, female, family or neutral */
    public static function fill(string $text, string $kind, string $first, string $last, string $fallback, bool $nameFollows = false): string
    {
        $hasName = str_contains($text, '{Vorname}') || str_contains($text, '{Nachname}');
        $needsName = $kind !== 'neutral' && ($hasName || $nameFollows);
        if ($needsName && trim($last) === '') {
            return trim($fallback);
        }
        $values = $nameFollows ? ['{Vorname}' => '', '{Nachname}' => ''] : ['{Vorname}' => trim($first), '{Nachname}' => trim($last)];
        return trim((string) preg_replace('/ {2,}/u', ' ', strtr($text, $values)));
    }

    /**
     * For each merge field: the field that follows it in the same paragraph
     * with nothing but spaces in between (e.g. «Anrede_2» «Nachname»).
     *
     * @return array<string, string> field name => next field name
     */
    public static function followingFields(string $docx): array
    {
        $zip = new \ZipArchive();
        $tmp = tempnam(sys_get_temp_dir(), 'xsa');
        if ($tmp === false) {
            return [];
        }
        file_put_contents($tmp, $docx);
        $xml = '';
        if ($zip->open($tmp) === true) {
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
        }
        @unlink($tmp);
        return self::followingInXml($xml);
    }

    /** @return array<string, string> */
    public static function followingInXml(string $xml): array
    {
        $next = [];
        preg_match_all('/<w:p[ >].*?<\/w:p>/s', $xml, $paragraphs);
        foreach ($paragraphs[0] as $p) {
            // tokens in order: simple fields, complex field parts, text
            preg_match_all('/<w:fldSimple\b[^>]*w:instr="([^"]*)"|<w:fldChar\b[^>]*w:fldCharType="(begin|separate|end)"|<w:instrText\b[^>]*>([^<]*)<\/w:instrText>|<w:t\b[^>]*>([^<]*)<\/w:t>|<\/w:fldSimple>/s', $p, $tokens, PREG_SET_ORDER);
            $last = null;
            $between = '';
            $state = 'text';
            $instr = '';
            $inSimple = false;
            foreach ($tokens as $t) {
                $field = null;
                if (($t[1] ?? '') !== '') {
                    $field = self::fieldName(html_entity_decode($t[1]));
                    $inSimple = true;
                } elseif ($t[0] === '</w:fldSimple>') {
                    $inSimple = false;
                    continue;
                } elseif (($t[2] ?? '') !== '') {
                    if ($t[2] === 'begin') {
                        $state = 'instr';
                        $instr = '';
                    } elseif ($t[2] === 'separate') {
                        $field = self::fieldName($instr);
                        $state = 'result';
                    } else {
                        if ($state === 'instr') {
                            $field = self::fieldName($instr);
                        }
                        $state = 'text';
                    }
                } elseif (isset($t[3]) && $t[3] !== '' && $state === 'instr') {
                    $instr .= html_entity_decode($t[3]);
                } elseif (isset($t[4]) && $state === 'text' && !$inSimple) {
                    $between .= html_entity_decode($t[4]);
                }
                if ($field !== null && $field !== '') {
                    if ($last !== null && trim($between) === '' && !isset($next[$last])) {
                        $next[$last] = $field;
                    }
                    $last = $field;
                    $between = '';
                }
            }
        }
        return $next;
    }

    private static function fieldName(string $instruction): string
    {
        return preg_match('/^\s*MERGEFIELD\s+("([^"]+)"|(\S+))/i', $instruction, $m) ? ($m[2] !== '' ? $m[2] : $m[3]) : '';
    }

    /** Does a merge field name stand for a name (Nachname, Elternname, Vorname …)? */
    public static function isNameField(string $field): bool
    {
        return (bool) preg_match('/name/i', $field);
    }
}
