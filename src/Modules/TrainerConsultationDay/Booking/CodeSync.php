<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Registration codes are created automatically: one per letter (recipient
 * of "one letter per"), as soon as the group of the consultation day
 * exists. Letters that already have a code keep it; a code is never
 * created twice. Without group or company role nothing is created.
 */
final class CodeSync
{
    /** Length of the stored recipient key (xsa_tcd_reg_code.recipient_key). */
    public const KEY_LENGTH = 255;

    public function __construct(private readonly CodeStore $store)
    {
    }

    /** Key as stored; lookups must use it, or long keys would get a code every time. */
    public static function storedKey(string $key): string
    {
        return mb_substr($key, 0, self::KEY_LENGTH);
    }

    /**
     * Letters that would get a new code.
     *
     * @param array<string, string> $letters recipient key => label
     * @return list<string> recipient keys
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
     * Creates the missing codes.
     *
     * @param array<string, string> $letters recipient key => label
     * @param int|null $memberRole member role of the group, null = no group yet
     * @param int|null $companyRole global role of the companies, null = none chosen
     * @return int number of new codes
     */
    public function sync(int $entryId, array $letters, ?int $memberRole, ?int $companyRole, ?string $accessUntil): int
    {
        if ($memberRole === null || $memberRole <= 0 || $companyRole === null || $companyRole <= 0) {
            return 0;
        }
        $count = 0;
        foreach ($this->missing($entryId, $letters) as $key) {
            $this->store->create($entryId, $key, $letters[$key], $companyRole, [$memberRole], $accessUntil);
            $count++;
        }
        return $count;
    }
}
