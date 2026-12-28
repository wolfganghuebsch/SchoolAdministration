<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

use SchoolAdministration\Config\AccountDefaults;
use SchoolAdministration\Config\Settings;

/**
 * Accounts the plugin created (or took over) are deleted a set number of
 * days after the end of their access (ILIAS time limit), by the daily
 * deletion cron job (user decision 2026-12-16; setting in Modules ›
 * trainer consultation day › Aufbewahrung). Accounts without an end of
 * access are never touched. The persons get the usual deletion e-mail if
 * it is switched on in Accounts & access. After an update from a version
 * without this deletion it is off until somebody switches it on (user
 * decision 2026-12-26).
 */
final class AccountRetention
{
    public const DEFAULT_DAYS = 30;
    /** The first version with this deletion. */
    private const SINCE = '1.7.44';
    private const ENABLED = 'account_retention_enabled';
    private const DAYS = 'account_retention_days';

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly Settings $settings = new Settings()
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->settings->getBool(self::ENABLED, true);
    }

    public function getDays(): int
    {
        return $this->settings->getInt(self::DAYS, self::DEFAULT_DAYS);
    }

    public function save(bool $enabled, int $days): void
    {
        $this->settings->setBool(self::ENABLED, $enabled);
        $this->settings->set(self::DAYS, (string) max(0, $days));
    }

    /**
     * DB step 105: switch it off, because the version before the update did
     * not delete accounts yet? Empty = new installation.
     */
    public static function isOffAfterUpdateFrom(string $version): bool
    {
        return $version !== '' && version_compare($version, self::SINCE, '<');
    }

    /** Is an account with this end of access due (pure, for tests)? */
    public static function isDue(?int $until, int $days, int $now): bool
    {
        return $until !== null && $until > 0 && $until + $days * 86400 < $now;
    }

    /** @return list<int> plugin accounts whose access ended more than the period ago */
    public function dueAccounts(?int $now = null): array
    {
        $now ??= time();
        $days = $this->getDays();
        $due = [];
        foreach (array_keys((new AccountRepository($this->db))->all()) as $usrId) {
            $info = AccountService::info($usrId);
            if ($info['exists'] && self::isDue($info['until'], $days, $now)) {
                $due[] = $usrId;
            }
        }
        return $due;
    }

    /** @return int deleted accounts (0 while switched off) */
    public function run(): int
    {
        if (!$this->isEnabled()) {
            return 0;
        }
        $due = $this->dueAccounts();
        return $due === [] ? 0 : (new AccountService($this->db))->delete($due, null, (new AccountDefaults())->deleteMail());
    }
}
