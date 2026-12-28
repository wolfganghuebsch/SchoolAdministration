<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Login name of a pre-created trainer account: short, easy to remember
 * and to type, WITHOUT hyphens: "<prefix><word><number>", e.g.
 * "azedeka01", "azaldi02" (without prefix: "aldi01"). At most 16
 * characters, lower case, umlauts transliterated, only a-z and 0-9
 * (allowed by ilUtil::isLogin), unique.
 *
 * The word is the first meaningful word of the company name: legal forms
 * and filler words (GmbH, & Co., KG, e. K., AG, mbH, Ausbildung, und, ...)
 * and single letters are dropped; a very long word is cut to 10
 * characters.
 */
final class LoginName
{
    public const MAX_LENGTH = 16;
    public const STEM_LENGTH = 10;
    public const PREFIX_LENGTH = 5;
    public const DEFAULT_PREFIX = 'az';
    private const FALLBACK = 'betrieb';
    /** Accounts of parents: prefix (setting) and the word if no name is usable. */
    public const PARENTS_PREFIX = 'el';
    private const PARENTS = 'eltern';

    /** Legal forms and filler words (already transliterated, lower case). */
    private const FILLER = [
        'gmbh', 'mbh', 'co', 'kg', 'kgaa', 'ag', 'ek', 'ohg', 'gbr', 'ug', 'haftungsbeschraenkt', 'se', 'ev',
        'eg', 'ltd', 'inc', 'gmbhco', 'cokg', 'und', 'ausbildung', 'der', 'die', 'das', 'fuer', 'von',
    ];

    /** "Autohaus Müller GmbH & Co. KG" -> "autohaus-mueller-gmbh-co-kg" (all words). */
    public static function slug(string $company): string
    {
        $text = self::ascii($company);
        $text = trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');
        return $text !== '' ? $text : self::FALLBACK;
    }

    /** "EDEKA Sitt GmbH" -> "edeka", "A. A. Ausbildung Arbeit Plus GmbH" -> "arbeit" (one whole word). */
    public static function stem(string $company, int $maxLength = self::STEM_LENGTH): string
    {
        $words = preg_split('/[^a-z0-9]+/', self::ascii($company), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_filter(
            $words,
            static fn(string $w) => strlen($w) > 1 && !in_array($w, self::FILLER, true)
        ));
        $stem = substr($words[0] ?? '', 0, max(1, $maxLength));
        return $stem !== '' ? $stem : self::FALLBACK;
    }

    /** What the login of parents is made of: the last name of the first parent ("Erika Muster, Max Muster" -> "Muster"). */
    public static function family(string $names): string
    {
        $words = preg_split('/\s+/u', trim(explode(',', $names)[0])) ?: [];
        $name = (string) end($words);
        return self::stem($name) === self::FALLBACK ? self::PARENTS : $name;
    }

    /** Prefix from the settings: a-z0-9, at most 5 characters, '' = none. */
    public static function prefix(string $prefix): string
    {
        return substr((string) preg_replace('/[^a-z0-9]+/', '', self::ascii($prefix)), 0, self::PREFIX_LENGTH);
    }

    /** "azaldi" (without number). */
    public static function base(string $company, string $prefix = self::DEFAULT_PREFIX): string
    {
        $prefix = self::prefix($prefix);
        $room = self::MAX_LENGTH - 2 - strlen($prefix);
        return $prefix . self::stem($company, min(self::STEM_LENGTH, max(3, $room)));
    }

    /** True if the login already follows the scheme for this company ("azaldi07"). */
    public static function fits(string $login, string $company, string $prefix = self::DEFAULT_PREFIX): bool
    {
        return (bool) preg_match('/^' . preg_quote(self::base($company, $prefix), '/') . '\d{2,}$/', $login);
    }

    /**
     * First free name "<base>01", "<base>02", ...
     *
     * @param callable(string): bool $exists true if the login is taken
     */
    public static function make(string $company, callable $exists, string $prefix = self::DEFAULT_PREFIX): string
    {
        $base = self::base($company, $prefix);
        for ($number = 1; $number < 100000; $number++) {
            $login = $base . str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            if (!$exists($login)) {
                return $login;
            }
        }
        throw new \RuntimeException('No free login name for ' . $base);
    }

    private static function ascii(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ç' => 'c', 'ñ' => 'n', 'ø' => 'o', 'å' => 'a', 'æ' => 'ae', 'œ' => 'oe']);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            $text = is_string($converted) ? strtolower($converted) : $text;
        }
        return $text;
    }
}
