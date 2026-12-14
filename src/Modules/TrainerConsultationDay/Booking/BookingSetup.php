<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * What "Set up booking" created for an entry: references to the native
 * ILIAS group and booking pool (only the ref ids are stored), the home
 * category and where the company role starts after login.
 */
final class BookingSetup
{
    /** Booking view of the plugin (the SchoolAdministration object). */
    public const LOGIN_VIEW = 'view';
    public const LOGIN_DASHBOARD = 'dashboard';
    /** Since 0.26.0 only these two (old "group" and "pool" became "view", DB step 41). */
    public const LOGIN_TARGETS = [self::LOGIN_VIEW, self::LOGIN_DASHBOARD];

    /** Access of the trainers: pre-created local accounts (default) or registration with code. */
    public const ACCESS_ACCOUNTS = 'accounts';
    public const ACCESS_CODE = 'code';
    public const ACCESS_MODES = [self::ACCESS_ACCOUNTS, self::ACCESS_CODE];

    /** Max. bookings per trainer (overall limit of the pool). */
    public const DEFAULT_MAX_BOOKINGS = 3;

    public function __construct(
        public readonly int $entryId,
        public int $catRefId = 0,
        public int $grpRefId = 0,
        public int $poolRefId = 0,
        public string $loginTarget = '',
        public string $accessMode = self::ACCESS_ACCOUNTS,
        public int $maxBookings = self::DEFAULT_MAX_BOOKINGS
    ) {
        $this->maxBookings = max(1, min(99, $this->maxBookings));
        if (!in_array($this->accessMode, self::ACCESS_MODES, true)) {
            $this->accessMode = self::ACCESS_ACCOUNTS;
        }
    }

    public function usesAccounts(): bool
    {
        return $this->accessMode === self::ACCESS_ACCOUNTS;
    }
}
