<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;

/**
 * Operations on the accounts of the plugin (mapping xsa_account) with the
 * core user API. Every method that changes or deletes a user first checks
 * the mapping (AccountScope): other ILIAS users are never touched.
 */
final class AccountService
{
    private AccountRepository $repo;

    public function __construct(private readonly \ilDBInterface $db)
    {
        $this->repo = new AccountRepository($db);
    }

    public function repository(): AccountRepository
    {
        return $this->repo;
    }

    /**
     * Pre-created accounts of an entry that were never used and do not
     * follow the login scheme yet: old -> new name.
     *
     * @return list<array{usr_id: int, old: string, new: string}>
     */
    public function renamePlan(int $entryId, string $prefix, bool $parents = false): array
    {
        $accounts = [];
        $rows = $this->repo->byEntry($entryId);
        foreach ($this->repo->accountsByKey($entryId) as $usrId) {
            $login = (string) \ilObjUser::_lookupLogin($usrId);
            if ($login === '') {
                continue;
            }
            $accounts[] = [
                'usr_id' => $usrId,
                'login' => $login,
                'company' => $parents ? LoginName::family($rows[$usrId]['label'] ?? '') : ($rows[$usrId]['label'] ?? ''),
                'used' => !StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId)),
            ];
        }
        return LoginRename::plan($accounts, $prefix, [IliasAccountStore::class, 'loginTaken']);
    }

    /**
     * Renames the planned accounts with the core method (ilObjUser::updateLogin)
     * and sets their profile like new accounts (names empty, company as
     * institution). Only plugin accounts that were never used.
     *
     * @param list<array{usr_id: int, old: string, new: string}> $plan
     * @return int number of renamed accounts
     */
    public function rename(int $entryId, array $plan): int
    {
        $own = $this->repo->byEntry($entryId);
        $count = 0;
        foreach ($plan as $p) {
            $usrId = $p['usr_id'];
            if (!isset($own[$usrId]) || !StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId))
                || IliasAccountStore::loginTaken($p['new'])) {
                continue;
            }
            try {
                $user = new \ilObjUser($usrId);
                if ($user->updateLogin($p['new'])) {
                    $profile = IliasAccountStore::profile($own[$usrId]['label']);
                    $user->setFirstname($profile['firstname']);
                    $user->setLastname($profile['lastname']);
                    $user->setInstitution($profile['institution']);
                    $user->setProfileIncomplete(true);
                    $user->update();
                    $count++;
                }
            } catch (\Throwable $e) {
                global $DIC;
                $DIC->logger()->root()->warning('xsa rename account ' . $usrId . ': ' . $e->getMessage());
            }
        }
        return $count;
    }

    /** Last login of the user, '' if never logged in. */
    public static function lastLogin(int $usrId): string
    {
        $last = \ilObjUser::_lookupLastLogin($usrId);
        return StartPassword::mayPrint($last) ? '' : $last;
    }

    /**
     * Planned start password for a plugin account that was never used; null
     * if the account was used already (then no password is ever printed).
     * Nothing is changed yet: setStartPassword() sets it once the letters
     * were created successfully.
     */
    public function planStartPassword(int $usrId): ?string
    {
        if (AccountScope::filter([$usrId], $this->repo->all()) === [] || !StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId))) {
            return null;
        }
        return StartPassword::forLetter(
            static fn(string $p) => \ilSecuritySettingsChecker::isPassword($p),
            \SchoolAdministration\Config\StartPasswordFormat::format(),
            \SchoolAdministration\Config\StartPasswordFormat::length()
        );
    }

    /** Sets a planned start password (after the letters were created). */
    public function setStartPassword(int $usrId, string $password): void
    {
        if (AccountScope::filter([$usrId], $this->repo->all()) === [] || !StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId))) {
            return;
        }
        $user = new \ilObjUser($usrId);
        $user->resetPassword($password, $password);
        // never used: the questions after the login as set in the administration
        $row = $this->repo->all()[$usrId] ?? null;
        $label = (string) ($row['label'] ?? '');
        (new \SchoolAdministration\Config\AccountDefaults())->apply($user, $label, true, $this->firstWord((int) ($row['entry_id'] ?? 0)));
    }

    /**
     * The end of the access moves with the day. Only accounts that still
     * have the end the plugin set; one changed by hand stays.
     */
    public function moveAccess(int $entryId, ?string $oldUntil, ?string $newUntil): void
    {
        $old = IliasAccountStore::accessWindow($oldUntil, time());
        $new = IliasAccountStore::accessWindow($newUntil, time());
        foreach (array_keys($this->repo->byEntry($entryId)) as $usrId) {
            try {
                if (!$this->userExists((int) $usrId)) {
                    continue;
                }
                $user = new \ilObjUser((int) $usrId);
                $same = $old['unlimited'] ? (bool) $user->getTimeLimitUnlimited() : !$user->getTimeLimitUnlimited() && (int) $user->getTimeLimitUntil() === $old['until'];
                if (!$same) {
                    continue;
                }
                $user->setTimeLimitUnlimited($new['unlimited']);
                $user->setTimeLimitUntil($new['until']);
                $user->update();
            } catch (\Throwable $e) {
                global $DIC;
                $DIC->logger()->root()->warning('xsa access of account ' . $usrId . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Deletes plugin accounts (core ilObjUser::delete) and their mapping.
     *
     * @param list<int> $usrIds requested ids
     * @param int|null $entryId only accounts of this entry
     * @param bool $notify e-mail to the persons concerned (unticked in the confirmation: none at all)
     * @return int number of deleted accounts
     */
    public function delete(array $usrIds, ?int $entryId = null, bool $notify = true): int
    {
        $allowed = AccountScope::filter($usrIds, $this->repo->all(), $entryId);
        $deleted = [];
        foreach ($allowed as $usrId) {
            // one account that cannot be deleted never stops the others (e.g. it was
            // deleted in the meantime by another request or in the user administration)
            try {
                if ($this->userExists($usrId)) {
                    $user = new \ilObjUser($usrId);
                    // before deleting: tell the person, so nobody tries to log in again
                    if ($notify) {
                        $this->notifyDeleted($user);
                    }
                    $user->delete();
                }
            } catch (\Throwable $e) {
                global $DIC;
                $DIC->logger()->root()->warning('xsa: account ' . $usrId . ' not deleted: ' . $e->getMessage());
            }
            // gone (now or before): forget it; still there after an error: keep it listed
            if (!$this->userExists($usrId)) {
                $deleted[] = $usrId;
            }
        }
        $this->repo->delete($deleted);
        return count($deleted);
    }

    /** Read from the database, not the object cache (it may still know a user deleted just now). */
    private function userExists(int $usrId): bool
    {
        return $this->db->numRows($this->db->queryF(
            'SELECT 1 FROM object_data WHERE obj_id = %s AND type = %s',
            ['integer', 'text'],
            [$usrId, 'usr']
        )) > 0;
    }

    /**
     * E-mail to the address of the account (the ILIAS inbox is gone with
     * the account): access deleted, a login is no longer possible. Only
     * through the ILIAS mail system (ilMail, system sender, queued like all
     * ILIAS mails; it follows the mail administration, e.g. no external
     * mails on a test server). Errors never stop the deletion.
     */
    private function notifyDeleted(\ilObjUser $user): void
    {
        global $DIC;
        $email = trim($user->getEmail());
        if ($email === '' || !\ilUtil::is_email($email)) {
            return;
        }
        try {
            $plugin = $DIC['component.factory']->getPlugin('xsa');
            $errors = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
                $email,
                '',
                '',
                $plugin->txt('acc_deleted_mail_subject'),
                sprintf($plugin->txt('acc_deleted_mail_body'), $user->getLogin()),
                []
            );
            if ($errors !== []) {
                $DIC->logger()->root()->warning('xsa: deletion mail not sent (' . count($errors) . ' errors)');
            }
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa: deletion mail failed: ' . $e->getMessage());
        }
    }

    /**
     * Applies the account defaults of the administration to all pre-created
     * plugin accounts (not to accounts registered with a code).
     *
     * @return int number of accounts
     */
    public function applyDefaults(): int
    {
        $defaults = new \SchoolAdministration\Config\AccountDefaults();
        $count = 0;
        foreach ($this->repo->all() as $usrId => $row) {
            if ($row['origin'] !== AccountRepository::ORIGIN_ACCOUNT || !$this->userExists($usrId)) {
                continue;
            }
            $fresh = StartPassword::mayPrint(\ilObjUser::_lookupLastLogin($usrId));
            $defaults->apply(new \ilObjUser($usrId), $row['label'], $fresh, $this->firstWord($row['entry_id']));
            $count++;
        }
        return $count;
    }

    /** "Betrieb", or "Eltern" on a day for parents. */
    private function firstWord(int $entryId): string
    {
        return IliasAccountStore::firstWord(Audience::isParents(Audience::ofEntry($this->db, $entryId)));
    }

    /** Deletes all plugin accounts of an entry (entry or object deleted). */
    public function deleteEntry(int $entryId, bool $notify = true): int
    {
        return $this->delete(array_keys($this->repo->byEntry($entryId)), $entryId, $notify);
    }

    /**
     * Takes over accounts that registered with a code of this day: members
     * (not admins) of the plugin's group with the company role, created
     * after the first code, not yet in the mapping.
     *
     * @return int number of accounts taken over
     */
    public function takeOverCodeAccounts(int $objId, int $entryId, int $groupRefId, int $companyRole, int $since): int
    {
        global $DIC;
        if ($groupRefId <= 0 || !\ilObject::_exists($groupRefId, true, 'grp')) {
            return 0;
        }
        $mapped = $this->repo->all();
        $review = $DIC->rbac()->review();
        $count = 0;
        foreach (\ilGroupParticipants::_getInstanceByObjId(\ilObject::_lookupObjId($groupRefId))->getMembers() as $usrId) {
            $usrId = (int) $usrId;
            if (isset($mapped[$usrId]) || !$review->isAssigned($usrId, $companyRole)) {
                continue;
            }
            $created = (int) strtotime((string) \ilObject::_lookupCreationDate($usrId));
            if ($since > 0 && $created > 0 && $created < $since) {
                continue;
            }
            $this->repo->add($usrId, $objId, $entryId, null, \ilObjUser::_lookupFullname($usrId), AccountRepository::ORIGIN_CODE);
            $count++;
        }
        return $count;
    }

    /**
     * Booked appointments per user in a booking pool (cancelled ones not counted).
     *
     * @return array<int, int> usr_id => count
     */
    public static function bookingCounts(int $poolRefId): array
    {
        if ($poolRefId <= 0 || !\ilObject::_exists($poolRefId, true, 'book')) {
            return [];
        }
        $objectIds = array_map(
            static fn(array $o) => (int) $o['booking_object_id'],
            \ilBookingObject::getList(\ilObject::_lookupObjId($poolRefId))
        );
        if ($objectIds === []) {
            return [];
        }
        $counts = [];
        $list = \ilBookingReservation::getList($objectIds, 100000, 0, ['status' => -\ilBookingReservation::STATUS_CANCELLED]);
        foreach ($list['data'] as $row) {
            $usrId = (int) $row['user_id'];
            $counts[$usrId] = ($counts[$usrId] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * Display data of an account.
     *
     * @return array{login: string, firstname: string, lastname: string, email: string, last_login: string, until: ?int, unlimited: bool, profile_complete: bool, exists: bool}
     */
    public static function info(int $usrId): array
    {
        if (!\ilObject::_exists($usrId, false, 'usr')) {
            return ['login' => '', 'firstname' => '', 'lastname' => '', 'email' => '', 'last_login' => '', 'until' => null, 'unlimited' => true, 'profile_complete' => false, 'exists' => false];
        }
        $user = new \ilObjUser($usrId);
        return [
            'login' => $user->getLogin(),
            'firstname' => $user->getFirstname(),
            'lastname' => $user->getLastname(),
            'email' => $user->getEmail(),
            'last_login' => self::lastLogin($usrId),
            'until' => $user->getTimeLimitUnlimited() ? null : $user->getTimeLimitUntil(),
            'unlimited' => $user->getTimeLimitUnlimited(),
            'profile_complete' => !$user->getProfileIncomplete(),
            'exists' => true,
        ];
    }
}
