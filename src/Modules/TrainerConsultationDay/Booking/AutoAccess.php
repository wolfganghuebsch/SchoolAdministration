<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Accounts\AccountSync;
use SchoolAdministration\Accounts\IliasAccountStore;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;

/**
 * Access of the trainers of one consultation day, created automatically
 * as soon as the group exists, depending on the mode of the day:
 * pre-created accounts (AccountSync) or registration codes (AutoCodes,
 * plus taking over the accounts that registered into the group).
 * Called after "Create now" / "Update", after new or re-read data, after
 * saving the field mapping and before letters are shown.
 */
final class AutoAccess
{
    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilPlugin $plugin
    ) {
    }

    private static function staleKey(int $entryId): string
    {
        return 'tcd_acc_stale_' . $entryId;
    }

    /**
     * New data read (upload, add, re-read): the pre-created accounts are
     * outdated. Printing is blocked until "Aktualisieren" in step 3
     * deletes the never used accounts and creates them again from the
     * new data. Used accounts stay. Never on a locked day.
     *
     * @return int number of outdated (never used) accounts
     */
    public static function markOutdatedQuietly(Entry $entry): int
    {
        global $DIC;
        if (\SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($entry->id)) {
            return 0;
        }
        try {
            if (!(new BookingSetupRepository($DIC->database()))->get($entry->id)->usesAccounts()) {
                return 0;
            }
            $unused = self::unused($entry->id);
            if ($unused !== []) {
                (new \SchoolAdministration\Config\Settings())->set(self::staleKey($entry->id), '1');
            }
            return count($unused);
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa outdated accounts: ' . $e->getMessage());
            return 0;
        }
    }

    public static function isOutdated(int $entryId): bool
    {
        return (new \SchoolAdministration\Config\Settings())->get(self::staleKey($entryId), '') === '1';
    }

    /**
     * "Aktualisieren" in step 3 on outdated accounts: deletes the never
     * used accounts of the day (no mail); run() creates them again.
     *
     * @return int number of deleted accounts
     */
    public function renewOutdated(Entry $entry): int
    {
        if (!self::isOutdated($entry->id)) {
            return 0;
        }
        $deleted = (new AccountService($this->db))->delete(self::unused($entry->id), $entry->id, false);
        (new \SchoolAdministration\Config\Settings())->set(self::staleKey($entry->id), '');
        return $deleted;
    }

    /** Accounts "Aktualisieren" deletes and creates again (0 if not outdated). */
    public static function countOutdated(int $entryId): int
    {
        return self::isOutdated($entryId) ? count(self::unused($entryId)) : 0;
    }

    /** @return list<int> pre-created accounts of the entry that were never used */
    private static function unused(int $entryId): array
    {
        global $DIC;
        $unused = [];
        foreach ((new \SchoolAdministration\Accounts\AccountRepository($DIC->database()))->byEntry($entryId) as $usrId => $row) {
            if ($row['origin'] === \SchoolAdministration\Accounts\AccountRepository::ORIGIN_ACCOUNT
                && \SchoolAdministration\Accounts\StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId))) {
                $unused[] = $usrId;
            }
        }
        return $unused;
    }

    public static function runQuietly(Entry $entry, ?array $recipients = null): int
    {
        global $DIC;
        // locked day ("Als verschickt markieren"): no new accounts or codes
        if (\SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($entry->id)) {
            return 0;
        }
        try {
            // pre-created accounts: only the button in step 3 creates them
            if ((new BookingSetupRepository($DIC->database()))->get($entry->id)->usesAccounts()) {
                return 0;
            }
            return (new self($DIC->database(), $DIC['component.factory']->getPlugin('xsa')))->run($entry, $recipients);
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa trainer access: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * @param array<string, Recipient>|null $recipients one per letter; null = read them
     * @return int number of new accounts or codes
     */
    public function run(Entry $entry, ?array $recipients = null): int
    {
        // demo data never get ILIAS accounts, also no registration codes (a demo letter could create one)
        if (\SchoolAdministration\Demo\Demo::isDemo($entry->objId)) {
            return 0;
        }
        $setup = (new BookingSetupRepository($this->db))->get($entry->id);
        $codes = new AutoCodes($this->db);
        if (!$setup->usesAccounts()) {
            $count = $codes->run($entry, $recipients);
            $this->takeOverCodeAccounts($entry, $setup, $codes);
            return $count;
        }
        $memberRole = $codes->memberRole($entry->id);
        $companyRole = $codes->role($entry->id);
        if ($memberRole === null || $companyRole === null) {
            return 0;
        }
        // an account deleted in the user administration: its letter gets a new one
        (new AccountListRefresh($this->db))->removeDead($entry->id);
        return (new AccountSync($this->store($entry, $setup)))->sync(
            $entry->id,
            self::letterData($recipients ?? $codes->recipients($entry->id)),
            $memberRole,
            $companyRole,
            AccountAccess::accessUntil($entry->eventDate)
        );
    }

    /** New accounts or codes the next run would create (preview of "Create now" / "Update"). */
    public function countMissing(Entry $entry): int
    {
        $setup = (new BookingSetupRepository($this->db))->get($entry->id);
        $codes = new AutoCodes($this->db);
        if (!$setup->usesAccounts()) {
            return $codes->countMissing($entry);
        }
        return count((new AccountSync($this->store($entry, $setup)))->missing($entry->id, self::letterData($codes->recipients($entry->id))));
    }

    /**
     * @param array<string, Recipient> $recipients
     * @return array<string, array{company: string, email: string}>
     */
    public static function letterData(array $recipients): array
    {
        $data = [];
        foreach ($recipients as $key => $recipient) {
            $company = trim($recipient->get(F::COMPANY->value));
            $data[(string) $key] = [
                'company' => $company !== '' ? $company : $recipient->getDisplayName(),
                'email' => $recipient->getEmail(),
            ];
        }
        return $data;
    }

    private function store(Entry $entry, BookingSetup $setup): IliasAccountStore
    {
        $parents = Audience::isParents(Audience::ofEntry($this->db, $entry->id));
        return new IliasAccountStore($this->db, $entry->objId, $setup->grpRefId, AccountAccess::loginPrefix($parents), $parents);
    }

    /** Code mode: takes over the accounts that registered into the group (for lists and deletion). */
    public function takeOver(Entry $entry): void
    {
        $setup = (new BookingSetupRepository($this->db))->get($entry->id);
        if (!$setup->usesAccounts()) {
            $this->takeOverCodeAccounts($entry, $setup, new AutoCodes($this->db));
        }
    }

    private function takeOverCodeAccounts(Entry $entry, BookingSetup $setup, AutoCodes $codes): void
    {
        $role = $codes->role($entry->id);
        $all = (new RegistrationCodes($this->db))->getAll($entry->id);
        if ($role === null || $all === []) {
            return;
        }
        $since = min(array_map(static fn(array $c) => $c['generated'], $all));
        (new AccountService($this->db))->takeOverCodeAccounts($entry->objId, $entry->id, $setup->grpRefId, $role, $since);
    }
}
