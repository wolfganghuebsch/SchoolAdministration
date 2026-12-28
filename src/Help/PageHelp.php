<?php

declare(strict_types=1);

namespace SchoolAdministration\Help;

/**
 * What the page of this request is about, for the button "Hilfe": the keys
 * of the introductions shown, the first one is the page itself.
 */
final class PageHelp
{
    /** @var list<string> */
    private static array $keys = [];

    public static function shows(string $key): void
    {
        self::$keys[] = $key;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return self::$keys;
    }
}
