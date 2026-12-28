<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The marks of the class book (user message 2026-12-27): x present,
 * F absent and still open, E excused, A excused with a certificate, V late
 * (with minutes), U unexcused, I ignore: a record that is out of date, it
 * counts nowhere. Only the codes are stored; the meaning is
 * fixed here. A school can show other symbols for them (user message
 * 2026-12-27, "dass man die Symbole selbst definiert"): show() is the last
 * step before a mark is read by a person.
 */
final class Marks
{
    public const PRESENT = 'x';
    public const OPEN = 'F';
    public const EXCUSED = 'E';
    public const CERTIFICATE = 'A';
    public const LATE = 'V';
    public const UNEXCUSED = 'U';
    public const IGNORED = 'I';

    /** In the order of the buttons (user message 2026-12-27). */
    public const ALL = [self::PRESENT, self::OPEN, self::LATE, self::IGNORED, self::EXCUSED, self::CERTIFICATE, self::UNEXCUSED];
    /** Not taken in class but cleared up later: a group of their own (user message 2026-12-27). */
    public const CLEARED = [self::EXCUSED, self::CERTIFICATE, self::UNEXCUSED];
    public const MAX_MINUTES = 600;
    public const SYMBOL_LENGTH = 2;

    /** @var array<string, string> code => symbol of the school, only where it differs */
    private static array $symbols = [];

    public static function isPresent(string $mark): bool
    {
        return $mark === self::PRESENT || $mark === self::LATE;
    }

    public static function isAbsent(string $mark): bool
    {
        return self::counts($mark) && !self::isPresent($mark);
    }

    /** Neither empty nor ignored. */
    public static function counts(string $mark): bool
    {
        return $mark !== '' && $mark !== self::IGNORED;
    }

    /** A posted mark: one of the codes, else empty. */
    public static function clean(string $mark): string
    {
        return in_array($mark, self::ALL, true) ? $mark : '';
    }

    /** @param array<string, string> $symbols see ClassBookSettings::symbols() */
    public static function useSymbols(array $symbols): void
    {
        self::$symbols = $symbols;
    }

    /** A code or a text() with the symbols of the school: "V 10, E" becomes "/ 10, e". */
    public static function show(string $text): string
    {
        return self::$symbols === [] ? $text
            : (string) preg_replace_callback('/(^|, )([xFVIEAU])(?=$|[ ,])/', static fn(array $m): string => $m[1] . (self::$symbols[$m[2]] ?? $m[2]), $text);
    }

    /** Every code needs a symbol of its own, else null. @param array<string, string> $symbols code => symbol @return array<string, string>|null */
    public static function cleanSymbols(array $symbols): ?array
    {
        $all = [];
        foreach (self::ALL as $code) {
            $symbol = mb_substr(trim((string) ($symbols[$code] ?? '')), 0, self::SYMBOL_LENGTH);
            $all[$code] = $symbol !== '' ? $symbol : $code;
        }
        return count(array_unique($all)) === count($all) ? array_filter($all, static fn(string $s, string $code): bool => $s !== $code, ARRAY_FILTER_USE_BOTH) : null;
    }

    /** "V 10" for late with minutes, "V 10, E" once excused, else the code. */
    public static function text(string $mark, int $minutes, string $excuse = ''): string
    {
        if ($mark !== self::LATE) {
            return $mark;
        }
        return $mark . ($minutes > 0 ? ' ' . $minutes : '') . ($excuse !== '' ? ', ' . $excuse : '');
    }
}
