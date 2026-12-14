<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Accounts\AccountSync;
use SchoolAdministration\Accounts\IliasAccountStore;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Recipients\Recipient;

/**
 * Brings existing accounts and codes of an entry up to date with the
 * letters (after the field mapping changed). Only safe fields of accounts
 * that were never used: e-mail for sending and company (institution,
 * title, label in the plugin list); login names and passwords never
 * change. Codes only get their label, while unused. Accounts and codes
 * without a letter are listed, never deleted.
 */
final class AccessRefresh
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * Letter data of the current mapping: key => company, e-mail, label.
     *
     * @param array<string, Recipient> $recipients
     * @return array<string, array{company: string, email: string, label: string}>
     */
    public static function letters(array $recipients): array
    {
        $letters = [];
        foreach (AutoAccess::letterData($recipients) as $key => $data) {
            $letters[(string) $key] = $data + ['label' => $recipients[$key]->getDisplayName()];
        }
        return $letters;
    }

    /**
     * What a refresh would change.
     *
     * @param array<string, array{company: string, email: string, label: string}> $letters key => letter data
     * @param array<string, array{usr_id: int, company: string, email: string, used: bool}> $accounts stored key => account
     * @param array<string, array{label: string, used: bool}> $codes stored key => code
     * @return array{
     *     email: list<array{usr_id: int, key: string, old: string, new: string}>,
     *     company: list<array{usr_id: int, key: string, old: string, new: string}>,
     *     label: list<array{key: string, old: string, new: string}>,
     *     used: int,
     *     new: int,
     *     orphan: list<string>
     * }
     */
    public static function plan(array $letters, array $accounts, array $codes, bool $usesAccounts): array
    {
        $plan = ['email' => [], 'company' => [], 'label' => [], 'used' => 0, 'new' => 0, 'orphan' => []];
        $byStored = [];
        foreach ($letters as $key => $data) {
            $byStored[AccountSync::storedKey((string) $key)] ??= $data;
        }
        foreach ($accounts as $key => $a) {
            $key = (string) $key;
            $letter = $byStored[$key] ?? null;
            if ($letter === null) {
                $plan['orphan'][] = $key;
                continue;
            }
            $email = trim($letter['email']);
            $emailChanged = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strcasecmp($email, $a['email']) !== 0;
            $company = trim($letter['company']);
            $companyChanged = $company !== '' && $company !== $a['company'];
            if (!$emailChanged && !$companyChanged) {
                continue;
            }
            if ($a['used']) {
                $plan['used']++;
                continue;
            }
            if ($emailChanged) {
                $plan['email'][] = ['usr_id' => $a['usr_id'], 'key' => $key, 'old' => $a['email'], 'new' => $email];
            }
            if ($companyChanged) {
                $plan['company'][] = ['usr_id' => $a['usr_id'], 'key' => $key, 'old' => $a['company'], 'new' => $company];
            }
        }
        foreach ($codes as $key => $c) {
            $key = (string) $key;
            $letter = $byStored[CodeSync::storedKey($key)] ?? null;
            if ($letter === null) {
                $plan['orphan'][] = $key;
                continue;
            }
            $label = trim($letter['label']);
            if ($label === '' || $label === $c['label']) {
                continue;
            }
            if ($c['used']) {
                $plan['used']++;
                continue;
            }
            $plan['label'][] = ['key' => $key, 'old' => $c['label'], 'new' => $label];
        }
        $existing = $usesAccounts ? $accounts : $codes;
        foreach (array_keys($byStored) as $key) {
            if ($key !== '' && !isset($existing[$key])) {
                $plan['new']++;
            }
        }
        $plan['orphan'] = array_values(array_unique($plan['orphan']));
        return $plan;
    }

    /** True if the plan touches existing accounts or codes (then ask first). */
    public static function needsConfirmation(array $plan): bool
    {
        return $plan['email'] !== [] || $plan['company'] !== [] || $plan['label'] !== [] || $plan['orphan'] !== [];
    }

    /** Plan of the entry with its stored accounts and codes. */
    public function planFor(Entry $entry, array $recipients): array
    {
        $usesAccounts = (new BookingSetupRepository($this->db))->get($entry->id)->usesAccounts();
        return self::plan(self::letters($recipients), $this->accounts($entry->id), $this->codes($entry->id), $usesAccounts);
    }

    /** @return int changed accounts and codes */
    public function apply(int $entryId, array $plan): int
    {
        $users = [];
        foreach ($plan['email'] as $c) {
            $users[$c['usr_id']]['email'] = $c['new'];
        }
        foreach ($plan['company'] as $c) {
            $users[$c['usr_id']]['company'] = $c['new'];
        }
        $repo = new AccountRepository($this->db);
        foreach ($users as $usrId => $change) {
            // checked again: the account may have been used in the meantime
            if (!\ilObjUser::_exists($usrId) || AccountService::lastLogin($usrId) !== '') {
                unset($users[$usrId]);
                continue;
            }
            $user = new \ilObjUser($usrId);
            if (isset($change['email'])) {
                $user->setEmail($change['email']);
                $user->setDescription($change['email']);
            }
            if (isset($change['company'])) {
                $user->setInstitution(IliasAccountStore::profile($change['company'])['institution']);
                $user->setTitle($change['company']);
                $repo->updateLabel($usrId, $change['company']);
            }
            $user->update();
        }
        $codes = new RegistrationCodes($this->db);
        foreach ($plan['label'] as $c) {
            $codes->updateLabel($entryId, $c['key'], $c['new']);
        }
        return count($users) + count($plan['label']);
    }

    /** @return array<string, array{usr_id: int, company: string, email: string, used: bool}> */
    private function accounts(int $entryId): array
    {
        $rows = (new AccountRepository($this->db))->byEntry($entryId);
        $accounts = [];
        foreach ((new AccountRepository($this->db))->accountsByKey($entryId) as $key => $usrId) {
            $accounts[(string) $key] = [
                'usr_id' => $usrId,
                'company' => (string) ($rows[$usrId]['label'] ?? ''),
                'email' => \ilObjUser::_lookupEmail($usrId),
                'used' => AccountService::lastLogin($usrId) !== '',
            ];
        }
        return $accounts;
    }

    /** @return array<string, array{label: string, used: bool}> */
    private function codes(int $entryId): array
    {
        return array_map(
            static fn(array $c) => ['label' => $c['label'], 'used' => $c['used']],
            (new RegistrationCodes($this->db))->getAll($entryId)
        );
    }
}
