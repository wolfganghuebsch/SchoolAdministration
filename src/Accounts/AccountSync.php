<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Pre-created accounts are created with the button in step 3: one per
 * letter (recipient of "one letter per"), once the group exists.
 * Letters that already have an account keep it; never twice. Without
 * group or company role nothing is created.
 */
final class AccountSync
{
    public const KEY_LENGTH = 255;

    public function __construct(private readonly AccountStore $store)
    {
    }

    public static function storedKey(string $key): string
    {
        return mb_substr($key, 0, self::KEY_LENGTH);
    }

    /**
     * @param array<string, array{company: string, email: string}> $letters key => data
     * @return list<string> keys of letters without account
     */
    public function missing(int $entryId, array $letters): array
    {
        $existing = array_flip($this->store->existingKeys($entryId));
        $missing = [];
        foreach (array_keys($letters) as $key) {
            $key = (string) $key;
            $stored = self::storedKey($key);
            if ($key !== '' && !isset($existing[$stored])) {
                $missing[] = $key;
                $existing[$stored] = true;
            }
        }
        return $missing;
    }

    /**
     * @param array<string, array{company: string, email: string}> $letters key => data
     * @return int number of new accounts
     */
    public function sync(int $entryId, array $letters, ?int $memberRole, ?int $companyRole, ?string $accessUntil): int
    {
        if ($memberRole === null || $memberRole <= 0 || $companyRole === null || $companyRole <= 0) {
            return 0;
        }
        $count = 0;
        foreach ($this->missing($entryId, $letters) as $key) {
            $this->store->create($entryId, $key, $letters[$key]['company'], $letters[$key]['email'], $companyRole, $memberRole, $accessUntil);
            $count++;
        }
        return $count;
    }
}
