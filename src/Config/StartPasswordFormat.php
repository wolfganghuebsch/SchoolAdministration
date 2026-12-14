<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * How the start passwords in letters and the reminder mail look
 * (administration › Accounts & access): only digits or letters and digits,
 * and the length. If the password rules of the ILIAS administration do not
 * accept it, a password following those rules is used instead.
 */
final class StartPasswordFormat
{
    public const DIGITS = 'digits';
    public const MIXED = 'mixed';
    public const FORMATS = [self::DIGITS, self::MIXED];
    public const DEFAULT_FORMAT = self::DIGITS;
    public const DEFAULT_LENGTH = 6;
    public const MIN_LENGTH = 4;
    public const MAX_LENGTH = 20;
    private const SETTING_FORMAT = 'start_pw_format';
    private const SETTING_LENGTH = 'start_pw_length';

    public static function format(): string
    {
        $format = (new Settings())->get(self::SETTING_FORMAT, self::DEFAULT_FORMAT);
        return in_array($format, self::FORMATS, true) ? $format : self::DEFAULT_FORMAT;
    }

    public static function length(): int
    {
        return self::clamp((int) (new Settings())->get(self::SETTING_LENGTH, (string) self::DEFAULT_LENGTH));
    }

    public static function save(string $format, int $length): void
    {
        $settings = new Settings();
        $settings->set(self::SETTING_FORMAT, in_array($format, self::FORMATS, true) ? $format : self::DEFAULT_FORMAT);
        $settings->set(self::SETTING_LENGTH, (string) self::clamp($length));
    }

    public static function clamp(int $length): int
    {
        return max(self::MIN_LENGTH, min(self::MAX_LENGTH, $length > 0 ? $length : self::DEFAULT_LENGTH));
    }
}
