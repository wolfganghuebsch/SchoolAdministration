<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * One booking object of the pool (without schedule) = one appointment of
 * one team: team, start and end time ("13:30", "14:00") on the day.
 */
final class SlotObject
{
    public function __construct(
        public readonly int $objectId,
        public readonly int $entryId,
        public readonly int $teamId,
        public readonly string $from,
        public readonly string $to
    ) {
    }

    /** "13:30-14:00", the format of SlotPlan::slots(). */
    public function slot(): string
    {
        return $this->from . '-' . $this->to;
    }

    /** Start as unix time on the date (Y-m-d). */
    public function startsAt(string $date): int
    {
        return (int) strtotime($date . ' ' . $this->from);
    }

    public function endsAt(string $date): int
    {
        return (int) strtotime($date . ' ' . $this->to);
    }
}
