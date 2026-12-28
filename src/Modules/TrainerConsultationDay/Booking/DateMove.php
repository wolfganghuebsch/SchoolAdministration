<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\NoticeRepository;

/**
 * The consultation day gets another date: the access of the companies ends
 * with the new date (else an account would end, and be deleted, before a
 * later day), and the reminder "… days before" goes out for the new date.
 */
final class DateMove
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function run(int $entryId, ?string $oldDate, ?string $newDate): void
    {
        if ($oldDate === $newDate) {
            return;
        }
        $old = AccountAccess::accessUntil($oldDate);
        $new = AccountAccess::accessUntil($newDate);
        (new AccountService($this->db))->moveAccess($entryId, $old, $new);
        (new RegistrationCodes($this->db))->moveAccess($entryId, $old, $new);
        (new NoticeRepository($this->db))->forgetReminded($entryId);
    }
}
