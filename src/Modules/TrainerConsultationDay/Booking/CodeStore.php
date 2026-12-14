<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Where the registration codes of the letters live: core ilRegistrationCode
 * plus the plugin's recipient <-> code link (RegistrationCodes). An
 * interface, so CodeSync can be tested without ILIAS.
 */
interface CodeStore
{
    /** @return list<string> recipient keys (letters) that have a code */
    public function existingKeys(int $entryId): array;

    /**
     * Creates ONE single-use core code for the letter and links it.
     *
     * @param list<int> $localRoles member role of the group
     * @param string|null $accessUntil last day of access (Y-m-d)
     */
    public function create(int $entryId, string $key, string $label, int $globalRole, array $localRoles, ?string $accessUntil): void;
}
