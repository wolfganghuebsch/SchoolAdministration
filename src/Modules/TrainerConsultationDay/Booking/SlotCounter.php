<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/** Free appointments of a pool or team. */
final class SlotCounter
{
    /** Free = total - booked, never below 0; null if the total is unknown (old pool with schedule). */
    public static function free(?int $total, int $booked): ?int
    {
        return $total === null ? null : max(0, $total - $booked);
    }
}
