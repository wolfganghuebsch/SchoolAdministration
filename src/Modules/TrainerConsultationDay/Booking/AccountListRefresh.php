<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Accounts\AccountSync;
use SchoolAdministration\Accounts\LoginName;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;

/**
 * "Refresh from the database" of the account lists (all accounts in the
 * administration, or the accounts of one entry), in one run:
 * 1. company (label in xsa_account) again from the current letter data of
 *    the entry (same key as at creation); the ILIAS profile stays untouched;
 * 2. rows whose ILIAS user, entry or object no longer exists are removed;
 * 3. ILIAS users with the company role and a login of the plugin's scheme
 *    for an entry, but not in the mapping, are only suggested ("found").
 */
final class AccountListRefresh
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * @param int|null $entryId null = all accounts (administration)
     * @return array{labels: int, removed: int, found: list<array{usr_id: int, entry_id: int, key: string, company: string}>}
     */
    public function run(?int $entryId): array
    {
        $repo = new AccountRepository($this->db);
        $dead = $this->removeDead($entryId);
        $rows = array_diff_key($this->rows($entryId), array_flip($dead));

        $companies = $this->companies(array_values(array_unique(array_column($rows, 'entry_id'))));
        $changes = self::labelChanges($rows, $companies);
        foreach ($changes as $usrId => $label) {
            $repo->updateLabel($usrId, $label);
        }
        return ['labels' => count($changes), 'removed' => count($dead), 'found' => $this->found($entryId)];
    }

    /**
     * Forgets rows whose ILIAS user, entry or object no longer exists (e.g. an
     * account deleted in the user administration), so its letter gets a new
     * account at the next "Aktualisieren".
     *
     * @return list<int> removed user ids
     */
    public function removeDead(?int $entryId): array
    {
        $rows = $this->rows($entryId);
        $dead = self::deadRows($rows, $this->liveUsers(array_keys($rows)), $this->liveEntries($rows));
        (new AccountRepository($this->db))->delete($dead);
        return $dead;
    }

    /**
     * Suggestions: users with the company role and a login of the scheme of
     * an entry (accounts mode) that are not in the mapping.
     *
     * @return list<array{usr_id: int, entry_id: int, key: string, company: string}>
     */
    public function found(?int $entryId): array
    {
        global $DIC;
        $role = (new AutoCodes($this->db))->companyRole();
        if ($role === null) {
            return [];
        }
        // the search goes by the role and the company names: not on a day for parents
        $entries = array_values(array_filter(
            $this->accountEntries($entryId),
            fn(int $id): bool => !Audience::isParents(Audience::ofEntry($this->db, $id))
        ));
        if ($entries === []) {
            return [];
        }
        $userIds = array_map('intval', $DIC->rbac()->review()->assignedUsers($role));
        $candidates = [];
        foreach ($this->liveUsers($userIds) as $usrId) {
            $candidates[$usrId] = (string) \ilObjUser::_lookupLogin($usrId);
        }
        $known = array_flip(array_keys((new AccountRepository($this->db))->all()));
        return self::foundAccounts($candidates, $known, $this->companies($entries), AccountAccess::loginPrefix());
    }

    /**
     * Takes over the selected suggestions (computed again, so only real
     * suggestions are added) with origin "found".
     *
     * @param list<int> $usrIds
     */
    public function takeOver(array $usrIds, ?int $entryId): int
    {
        $repo = new AccountRepository($this->db);
        $objIds = $this->objIdsOfEntries();
        $count = 0;
        foreach ($this->found($entryId) as $f) {
            if (in_array($f['usr_id'], $usrIds, true) && isset($objIds[$f['entry_id']])) {
                $repo->add($f['usr_id'], $objIds[$f['entry_id']], $f['entry_id'], $f['key'], $f['company'], AccountRepository::ORIGIN_FOUND);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Rows whose ILIAS user, entry or object no longer exists.
     *
     * @param array<int, array{usr_id: int, obj_id: int, entry_id: int}> $rows usr_id => row
     * @param list<int> $liveUsers users that exist
     * @param array<int, int> $liveEntries entry id => obj id of existing entries with existing object
     * @return list<int>
     */
    public static function deadRows(array $rows, array $liveUsers, array $liveEntries): array
    {
        $users = array_flip($liveUsers);
        $dead = [];
        foreach ($rows as $usrId => $row) {
            if (!isset($users[$usrId]) || ($liveEntries[$row['entry_id']] ?? null) !== $row['obj_id']) {
                $dead[] = (int) $usrId;
            }
        }
        return $dead;
    }

    /**
     * New company per row where the current data of its entry has another one.
     * Rows without key or whose key is no longer in the data stay unchanged.
     *
     * @param array<int, array{entry_id: int, recipient_key: ?string, label: string}> $rows
     * @param array<int, array<string, string>> $companies entry id => stored key => company
     * @return array<int, string> usr_id => new label
     */
    public static function labelChanges(array $rows, array $companies): array
    {
        $changes = [];
        foreach ($rows as $usrId => $row) {
            $key = $row['recipient_key'];
            if ($key === null || $key === '' || !isset($companies[$row['entry_id']][$key])) {
                continue;
            }
            $company = mb_substr($companies[$row['entry_id']][$key], 0, 255);
            if ($company !== '' && $company !== $row['label']) {
                $changes[(int) $usrId] = $company;
            }
        }
        return $changes;
    }

    /**
     * @param array<int, string> $candidates usr_id => login
     * @param array<int, mixed> $known usr_ids already in the mapping (as keys)
     * @param array<int, array<string, string>> $companies entry id => stored key => company
     * @return list<array{usr_id: int, entry_id: int, key: string, company: string}>
     */
    public static function foundAccounts(array $candidates, array $known, array $companies, string $prefix): array
    {
        $found = [];
        foreach ($candidates as $usrId => $login) {
            if ($login === '' || isset($known[$usrId])) {
                continue;
            }
            foreach ($companies as $entryId => $byKey) {
                foreach ($byKey as $key => $company) {
                    if (LoginName::fits($login, $company, $prefix)) {
                        $found[] = ['usr_id' => (int) $usrId, 'entry_id' => (int) $entryId, 'key' => (string) $key, 'company' => $company];
                        continue 3;
                    }
                }
            }
        }
        return $found;
    }

    private function rows(?int $entryId): array
    {
        $repo = new AccountRepository($this->db);
        return $entryId === null ? $repo->all() : $repo->byEntry($entryId);
    }

    /**
     * Read from object_data, not the object cache.
     *
     * @param list<int> $usrIds
     * @return list<int>
     */
    private function liveUsers(array $usrIds): array
    {
        if ($usrIds === []) {
            return [];
        }
        $set = $this->db->query('SELECT obj_id FROM object_data WHERE type = ' . $this->db->quote('usr', 'text')
            . ' AND ' . $this->db->in('obj_id', $usrIds, false, 'integer'));
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['obj_id'];
        }
        return $ids;
    }

    /** @return array<int, int> entry id => obj id, only entries whose object exists */
    private function liveEntries(array $rows): array
    {
        $entryIds = array_values(array_unique(array_column($rows, 'entry_id')));
        if ($entryIds === []) {
            return [];
        }
        $set = $this->db->query('SELECT id, obj_id FROM xsa_entry WHERE ' . $this->db->in('id', $entryIds, false, 'integer')
            . ' AND obj_id IN (SELECT obj_id FROM object_data WHERE type = ' . $this->db->quote(\ilSchoolAdministrationPlugin::ID, 'text') . ')');
        $live = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $live[(int) $row['id']] = (int) $row['obj_id'];
        }
        return $live;
    }

    /** @return array<int, int> entry id => obj id of all entries */
    private function objIdsOfEntries(): array
    {
        $set = $this->db->query('SELECT id, obj_id FROM xsa_entry');
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[(int) $row['id']] = (int) $row['obj_id'];
        }
        return $ids;
    }

    /** @return list<int> existing entries with pre-created accounts (all, or only this one) */
    private function accountEntries(?int $entryId): array
    {
        $set = $this->db->query('SELECT entry_id, access_mode FROM xsa_tcd_booking');
        $live = $this->objIdsOfEntries();
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $id = (int) $row['entry_id'];
            if ((string) $row['access_mode'] === BookingSetup::ACCESS_ACCOUNTS && isset($live[$id]) && ($entryId === null || $id === $entryId)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Current company per stored key, from the letter data of each entry.
     * An entry whose data cannot be read is left out (nothing changes there).
     *
     * @param list<int> $entryIds
     * @return array<int, array<string, string>>
     */
    private function companies(array $entryIds): array
    {
        global $DIC;
        $codes = new AutoCodes($this->db);
        $result = [];
        foreach ($entryIds as $entryId) {
            try {
                foreach (AutoAccess::letterData($codes->recipients($entryId)) as $key => $data) {
                    $result[$entryId][AccountSync::storedKey((string) $key)] = $data['company'];
                }
            } catch (\Throwable $e) {
                $DIC->logger()->root()->warning('xsa account refresh, entry ' . $entryId . ': ' . $e->getMessage());
            }
        }
        return $result;
    }
}
