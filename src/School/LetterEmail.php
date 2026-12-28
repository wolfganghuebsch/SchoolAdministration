<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * The e-mail address of a teacher in the letterhead of her letters
 * («Email_L»; user decision 2026-12-27, letter of the class teacher to the
 * company). Like the initials stored once per person (ILIAS user
 * preference) and shared by every module; without a stored value the
 * e-mail address of her ILIAS account applies.
 */
final class LetterEmail
{
    public const PREF = 'xsa_letter_email';

    public static function get(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        $stored = self::stored($userId);
        return $stored !== '' ? $stored : trim((string) \ilObjUser::_lookupEmail($userId));
    }

    /** Only the value stored in the plugin ('' = the account's address applies). */
    public static function stored(int $userId): string
    {
        return $userId > 0 ? trim((string) \ilObjUser::_lookupPref($userId, self::PREF)) : '';
    }

    /** Empty: back to the address of the account; an invalid address is not stored. */
    public static function set(int $userId, string $email): void
    {
        $email = trim($email);
        if ($userId <= 0 || ($email !== '' && !self::valid($email))) {
            return;
        }
        \ilObjUser::_writePref($userId, self::PREF, $email);
    }

    public static function valid(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
