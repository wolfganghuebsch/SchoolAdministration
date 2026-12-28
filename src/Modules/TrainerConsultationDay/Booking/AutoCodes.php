<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;

/**
 * Automatic registration codes of one consultation day (CodeSync wired to
 * ILIAS): after "Create now" / "Update", after new or re-read data, after
 * saving the field mapping and before the letters are shown.
 */
final class AutoCodes
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * Creates the codes of the letters without one.
     *
     * @param array<string, Recipient>|null $recipients one per letter; null = read them
     * @return int number of new codes
     */
    public function run(Entry $entry, ?array $recipients = null): int
    {
        $memberRole = $this->memberRole($entry->id);
        $companyRole = $this->role($entry->id);
        if ($memberRole === null || $companyRole === null) {
            return 0;
        }
        return (new CodeSync(new RegistrationCodes($this->db)))->sync(
            $entry->id,
            $this->labels($recipients ?? $this->recipients($entry->id)),
            $memberRole,
            $companyRole,
            AccountAccess::accessUntil($entry->eventDate)
        );
    }

    /**
     * Letters that get a new code with the next run (for the preview of
     * "Create now" / "Update": the group exists afterwards).
     */
    public function countMissing(Entry $entry): int
    {
        return count((new CodeSync(new RegistrationCodes($this->db)))->missing($entry->id, $this->labels($this->recipients($entry->id))));
    }

    /** Never breaks the caller (saving data, showing letters): errors are only logged. */
    public static function runQuietly(Entry $entry, ?array $recipients = null): int
    {
        global $DIC;
        try {
            return (new self($DIC->database()))->run($entry, $recipients);
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa registration codes: ' . $e->getMessage());
            return 0;
        }
    }

    /** Global role of the companies (plugin administration, tab Roles), null if none. */
    public function companyRole(): ?int
    {
        return $this->roleOf(Entity::COMPANIES);
    }

    /** Global role of the accounts of a day: companies or parents, null if none is chosen. */
    public function role(int $entryId): ?int
    {
        return $this->roleOf(Audience::entity(Audience::ofEntry($this->db, $entryId)));
    }

    private function roleOf(Entity $entity): ?int
    {
        global $DIC;
        $roles = (new RoleCatalog($DIC->rbac()->review()))->filterValid((new EntityRoleRepository($this->db))->getRoles($entity));
        return $roles[0] ?? null;
    }

    /** Member role of the group of the day, null while there is no group. */
    public function memberRole(int $entryId): ?int
    {
        $refId = (new BookingSetupRepository($this->db))->get($entryId)->grpRefId;
        if ($refId <= 0 || !\ilObject::_exists($refId, true, 'grp') || \ilObject::_isInTrash($refId)) {
            return null;
        }
        $role = (new \ilObjGroup($refId, true))->getDefaultMemberRole();
        return $role > 0 ? $role : null;
    }

    /** @return array<string, Recipient> one recipient per letter, as in the letters */
    public function recipients(int $entryId): array
    {
        $sources = new SourceRepository($this->db);
        return (new RecipientGrouper())->group(
            $sources->getTrainees($entryId),
            $sources->getPlaceholderMapping($entryId)->groupColumn()
        );
    }

    /**
     * @param array<string, Recipient> $recipients
     * @return array<string, string> key => label
     */
    private function labels(array $recipients): array
    {
        $labels = [];
        foreach ($recipients as $key => $recipient) {
            $labels[(string) $key] = $recipient->getDisplayName();
        }
        return $labels;
    }
}
