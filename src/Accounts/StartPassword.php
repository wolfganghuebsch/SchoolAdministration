<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Start password for a letter (forRules()): at least 10 characters from
 * upper case, lower case letters and digits (each at least once), plus
 * what the password rules of the ILIAS administration require more
 * (length, counts, special character). Readable characters only (no
 * 0/O/o, 1/l/I). generate() is the long fallback and the password of
 * accounts without a letter. The caller checks the policy of this
 * installation (ilSecuritySettingsChecker::isPassword). It is never
 * stored by the plugin.
 */
final class StartPassword
{
    public const LENGTH = 12;
    /** Shortest start password of a letter, also if ILIAS requires less. */
    public const MIN_LENGTH = 10;
    /** Special character for a rule that requires one: easy to type. */
    private const SIMPLE_SPECIAL = '-';
    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const LOWER = 'abcdefghijkmnpqrstuvwxyz';
    private const DIGITS = '23456789';
    private const SPECIAL = '#+-?!';

    /**
     * Start password for the given rules: at least MIN_LENGTH (or the
     * policy's minimum), at least one upper case letter, one lower case
     * letter and one digit (or the policy's counts), a special character
     * if required; the rest from the full readable alphabet, shuffled,
     * starting with a letter. A maximum length of the policy is kept.
     */
    public static function forRules(
        int $minLength = 0,
        int $maxLength = 0,
        bool $special = false,
        int $upper = 0,
        int $lower = 0,
        int $shortest = self::MIN_LENGTH
    ): string {
        $chars = [];
        for ($i = 0, $n = max(1, $upper); $i < $n; $i++) {
            $chars[] = self::pick(self::UPPER);
        }
        for ($i = 0, $n = max(1, $lower); $i < $n; $i++) {
            $chars[] = self::pick(self::LOWER);
        }
        $chars[] = self::pick(self::DIGITS);
        if ($special) {
            $chars[] = self::SIMPLE_SPECIAL;
        }
        $length = max($shortest, $minLength, count($chars));
        if ($maxLength > 0) {
            $length = max(count($chars), min($length, $maxLength));
        }
        $all = self::UPPER . self::LOWER . self::DIGITS;
        while (count($chars) < $length) {
            $chars[] = self::pick($all);
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        // a letter at the start (easier to read and to type)
        foreach ($chars as $k => $c) {
            if (ctype_alpha($c)) {
                [$chars[0], $chars[$k]] = [$chars[$k], $chars[0]];
                break;
            }
        }
        return implode('', $chars);
    }

    /**
     * Start password for a letter following the password rules of the ILIAS
     * administration; the long password if it is not accepted.
     *
     * @param callable(string): bool $valid policy check of the installation
     */
    public static function forLetter(callable $valid, string $format = '', int $length = 0): string
    {
        // the format of the administration (e.g. 6 digits) if ILIAS accepts it
        for ($try = 0; $format !== '' && $try < 20; $try++) {
            $password = self::ofFormat($format, $length);
            if ($valid($password)) {
                return $password;
            }
        }
        $rules = \ilSecuritySettings::_getInstance();
        for ($try = 0; $try < 20; $try++) {
            $password = self::forRules(
                $rules->getPasswordMinLength(),
                $rules->getPasswordMaxLength(),
                $rules->isPasswordSpecialCharsEnabled(),
                $rules->getPasswordNumberOfUppercaseChars(),
                $rules->getPasswordNumberOfLowercaseChars()
            );
            if ($valid($password)) {
                return $password;
            }
        }
        return self::generate(self::LENGTH, $valid);
    }

    /**
     * Password of a format of the administration: "digits" (only digits)
     * or "mixed" (upper and lower case letters and digits, readable).
     */
    public static function ofFormat(string $format, int $length): string
    {
        $length = max(4, $length);
        if ($format === \SchoolAdministration\Config\StartPasswordFormat::DIGITS) {
            $password = '';
            for ($i = 0; $i < $length; $i++) {
                $password .= (string) random_int(0, 9);
            }
            return $password;
        }
        return self::forRules($length, $length, false, 0, 0, $length);
    }

    /** @param callable(string): bool|null $valid policy check of the installation */
    public static function generate(int $length = self::LENGTH, ?callable $valid = null): string
    {
        $length = max(10, $length);
        for ($try = 0; $try < 50; $try++) {
            $chars = [
                self::pick(self::UPPER), self::pick(self::UPPER),
                self::pick(self::DIGITS), self::pick(self::DIGITS),
                self::pick(self::SPECIAL),
            ];
            $all = self::UPPER . self::LOWER . self::DIGITS;
            while (count($chars) < $length - 1) {
                $chars[] = self::pick(count($chars) % 2 === 0 ? self::LOWER : $all);
            }
            // keep a letter at the start (easier to read and to type)
            $first = self::pick(self::LOWER);
            for ($i = count($chars) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
            }
            $password = $first . implode('', $chars);
            if ($valid === null || $valid($password)) {
                return $password;
            }
        }
        throw new \RuntimeException('No start password fits the password policy of this ILIAS.');
    }

    /** True if the password contains only readable characters. */
    public static function isReadable(string $password): bool
    {
        return (bool) preg_match('/^[' . preg_quote(self::UPPER . self::LOWER . self::DIGITS . self::SPECIAL, '/') . ']+$/', $password);
    }

    /**
     * A start password may only be printed for an account that has never
     * been used (no login yet); otherwise the trainer chose an own one.
     */
    public static function mayPrint(?string $lastLogin): bool
    {
        return $lastLogin === null || trim($lastLogin) === '' || str_starts_with($lastLogin, '0000');
    }

    private static function pick(string $alphabet): string
    {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
}
