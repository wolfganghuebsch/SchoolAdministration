<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Where the pre-created trainer accounts live (core ilObjUser plus the
 * plugin's mapping xsa_account). An interface, so AccountSync can be
 * tested without ILIAS.
 */
interface AccountStore
{
    /** @return list<string> recipient keys (letters) of the entry that have an account */
    public function existingKeys(int $entryId): array;

    /**
     * Creates ONE local account for the letter: company role, member of the
     * group, time limit, password change on first login.
     */
    public function create(int $entryId, string $key, string $company, string $email, int $companyRole, int $memberRole, ?string $accessUntil): void;
}
