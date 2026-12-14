<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Bookable appointments of one team: its appointment objects (pool
 * without schedule) that still have a free item (core
 * ilBookingReservation::isObjectAvailableNoSchedule) and have not started yet.
 */
final class FreeSlots
{
    /**
     * @param list<SlotObject> $objects appointment objects of the team
     * @param string $date Y-m-d of the consultation day
     * @param int $now unix time
     * @param callable(int): bool $isFree object id => a free item
     * @return list<array{object_id: int, from: int, to: int}> sorted by time
     */
    public static function compute(array $objects, string $date, int $now, callable $isFree): array
    {
        $slots = [];
        foreach ($objects as $object) {
            $from = $object->startsAt($date);
            $to = $object->endsAt($date);
            if ($from <= 0 || $to <= $from || $from <= $now || !$isFree($object->objectId)) {
                continue;
            }
            $slots[] = ['object_id' => $object->objectId, 'from' => $from, 'to' => $to];
        }
        usort($slots, static fn(array $a, array $b) => $a['from'] <=> $b['from']);
        return $slots;
    }

    /** The object is one of the bookable ones. */
    public static function contains(array $slots, int $objectId): bool
    {
        foreach ($slots as $slot) {
            if ($slot['object_id'] === $objectId) {
                return true;
            }
        }
        return false;
    }
}
