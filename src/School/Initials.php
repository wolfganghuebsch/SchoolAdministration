<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * The initials of a teacher for "Unser Zeichen" in letters («Kuerzel», «ZEI»).
 * Stored once per person (ILIAS user preference), so every module and every
 * class uses the same: entered in the Blauer Brief, they fill the Absentismus
 * letters too, and the other way round.
 */
final class Initials
{
    public const PREF = 'xsa_pr_initials';
    public const MAX = 10;

    public static function get(int $userId): string
    {
        return $userId > 0 ? trim((string) \ilObjUser::_lookupPref($userId, self::PREF)) : '';
    }

    public static function set(int $userId, string $initials): void
    {
        if ($userId > 0) {
            \ilObjUser::_writePref($userId, self::PREF, mb_substr(trim($initials), 0, self::MAX));
        }
    }
}
