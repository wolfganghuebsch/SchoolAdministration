<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Date format of a Word field switch ("\@ "dd.MM.yyyy""), tolerant: a
 * switch Word itself would not understand (e.g. "DD.MM.YYYY" in
 * typographic quotes) or no switch at all gives dd.MM.yyyy. Templates are
 * never changed; only the value filled in follows the switch.
 */
final class DateSwitch
{
    public const DEFAULT = 'dd.MM.yyyy';

    /** Word picture of the field instruction, DEFAULT if there is none or it is not usable. */
    public static function picture(string $instruction): string
    {
        $instruction = html_entity_decode($instruction, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if (!preg_match('/\\\\@\s*["“„”]?([^"“„”\\\\]*?)["“„”]?\s*(?:\\\\|$)/u', trim($instruction), $m)) {
            return self::DEFAULT;
        }
        $picture = trim($m[1]);
        // only day, month and year with separators; Word has no upper case D or Y
        if ($picture === '' || !preg_match('/^[dMy][dMy .\/-]*$/', $picture) || !preg_match('/d/', $picture)
            || !preg_match('/M/', $picture) || !preg_match('/y/', $picture)) {
            return self::DEFAULT;
        }
        return $picture;
    }

    /** The date formatted for the field ("\@" switch of the instruction or dd.MM.yyyy). */
    public static function format(\DateTimeInterface $date, string $instruction = ''): string
    {
        $php = strtr(self::picture($instruction), [
            'dddd' => 'l', 'ddd' => 'D', 'dd' => 'd', 'd' => 'j',
            'MMMM' => 'F', 'MMM' => 'M', 'MM' => 'm', 'M' => 'n',
            'yyyy' => 'Y', 'yy' => 'y',
        ]);
        return $date->format($php);
    }

    /** True if the instruction has a "\@" switch (a date field). */
    public static function hasSwitch(string $instruction): bool
    {
        return str_contains(html_entity_decode($instruction, ENT_QUOTES | ENT_XML1, 'UTF-8'), '\\@');
    }
}
