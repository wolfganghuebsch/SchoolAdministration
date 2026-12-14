<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Accounts\LoginName;

/**
 * Installation-wide settings of the pre-created accounts: prefix of the
 * login names and how long the accounts stay valid after the consultation
 * day (Accounts & access). Stored in the plugin settings.
 */
final class AccountAccess
{
    /** Days after the consultation day until the trainer accounts end. */
    public const SETTING_ACCESS_DAYS = 'trainer_access_days';
    /** Prefix of the login names of pre-created accounts ('' = none). */
    public const SETTING_LOGIN_PREFIX = 'acc_login_prefix';
    public const DEFAULT_ACCESS_DAYS = 14;

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    /** Prefix of new login names, default "az". */
    public static function loginPrefix(): string
    {
        $settings = new Settings();
        return LoginName::prefix(
            $settings->has(self::SETTING_LOGIN_PREFIX) ? $settings->get(self::SETTING_LOGIN_PREFIX) : LoginName::DEFAULT_PREFIX
        );
    }

    public function saveLoginPrefix(string $prefix): void
    {
        $this->settings->set(self::SETTING_LOGIN_PREFIX, LoginName::prefix($prefix));
    }

    public function accessDays(): int
    {
        return max(1, $this->settings->getInt(self::SETTING_ACCESS_DAYS, self::DEFAULT_ACCESS_DAYS));
    }

    public function saveAccessDays(int $days): void
    {
        $this->settings->set(self::SETTING_ACCESS_DAYS, (string) max(1, min(365, $days)));
    }

    /** Last day of access for a consultation day (Y-m-d), null without date. */
    public static function accessUntil(?string $eventDate): ?string
    {
        if ($eventDate === null || $eventDate === '') {
            return null;
        }
        return self::accessUntilFor($eventDate, (new Settings())->getInt(self::SETTING_ACCESS_DAYS, self::DEFAULT_ACCESS_DAYS));
    }

    /** Consultation day + days (at least 1), Y-m-d; null without date. */
    public static function accessUntilFor(?string $eventDate, int $days): ?string
    {
        if ($eventDate === null || $eventDate === '') {
            return null;
        }
        $time = strtotime($eventDate . ' +' . max(1, $days) . ' days');
        return $time !== false ? date('Y-m-d', $time) : null;
    }
}
