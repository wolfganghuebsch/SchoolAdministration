<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Guards every list and delete: only accounts in the plugin's mapping
 * (created or taken over by the plugin), and in the entry view only the
 * accounts of that entry. Other ILIAS users are never touched.
 */
final class AccountScope
{
    /** Value of the core data table when all rows are selected. */
    public const ALL = 'ALL_OBJECTS';

    /**
     * @param list<int|string> $requested user ids from the request; "ALL_OBJECTS" (core
     *        data table: all rows selected) stands for all accounts in the mapping
     * @param array<int, array{entry_id: int}> $mapping usr_id => mapping row
     * @return list<int> requested ids that the plugin may handle
     */
    public static function filter(array $requested, array $mapping, ?int $entryId = null): array
    {
        if (in_array(self::ALL, array_map('strval', $requested), true)) {
            $requested = array_keys($mapping);
        }
        $result = [];
        foreach (array_unique(array_map('intval', $requested)) as $usrId) {
            if ($usrId <= 0 || !isset($mapping[$usrId])) {
                continue;
            }
            if ($entryId !== null && (int) $mapping[$usrId]['entry_id'] !== $entryId) {
                continue;
            }
            $result[] = $usrId;
        }
        return $result;
    }
}
