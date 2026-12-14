<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Read-only view on a native ILIAS booking pool, only through the core
 * classes (ilObjBookingPool, ilBookingObject, ilBookingReservation).
 * Nothing is copied into the plugin. Since 0.20.0 the pool of "Set up
 * booking" has no schedule: one booking object (one item) per appointment.
 */
final class BookingPool
{
    private int $objId;
    /** @var list<array<string, mixed>>|null */
    private ?array $objects = null;
    private ?bool $schedule = null;

    /** @param list<int> $objectIds only these booking objects ([] = all) */
    private function __construct(public readonly int $refId, private readonly array $objectIds = [])
    {
        $this->objId = (int) \ilObject::_lookupObjId($refId);
    }

    /**
     * The pool if the ref id is an existing booking pool (not in the
     * trash); with object ids only these booking objects of the pool (the
     * appointments of one team).
     *
     * @param list<int> $objectIds
     */
    public static function get(int $refId, array $objectIds = []): ?self
    {
        if ($refId <= 0 || \ilObject::_lookupType($refId, true) !== 'book' || \ilObject::_isInTrash($refId)) {
            return null;
        }
        return new self($refId, $objectIds);
    }

    public function getTitle(): string
    {
        return (string) \ilObject::_lookupTitle($this->objId);
    }

    /** Permalink: opens the core list of the pool ("Book" per appointment). */
    public function getLink(): string
    {
        return \ilLink::_getStaticLink($this->refId, 'book');
    }

    /** Old pool with schedule (before 0.20.0): read only, must be deleted and created again. */
    public function hasSchedule(): bool
    {
        return $this->schedule ??= (new \ilObjBookingPool($this->refId, true))->getScheduleType() !== \ilObjBookingPool::TYPE_NO_SCHEDULE;
    }

    /** Number of bookable appointments (items of the objects); null for an old pool with schedule. */
    public function getTotal(): ?int
    {
        if ($this->hasSchedule()) {
            return null;
        }
        return array_sum(array_map(static fn(array $o) => max(1, (int) ($o['nr_items'] ?? 1)), $this->objects()));
    }

    /**
     * Reservations that are not cancelled, optionally of one user only.
     *
     * @return list<array{id: int, object_id: int, object: string, user_id: int, from: int, to: int, message: string}>
     */
    public function getReservations(?int $userId = null): array
    {
        $ids = array_map(static fn(array $o) => (int) $o['booking_object_id'], $this->objects());
        if ($ids === []) {
            return [];
        }
        $list = \ilBookingReservation::getList($ids, 100000, 0, ['status' => -\ilBookingReservation::STATUS_CANCELLED])['data'] ?? [];
        $result = [];
        foreach ($list as $row) {
            if ($userId !== null && (int) $row['user_id'] !== $userId) {
                continue;
            }
            $result[] = [
                'id' => (int) $row['booking_reservation_id'],
                'object_id' => (int) ($row['object_id'] ?? 0),
                'object' => (string) ($row['title'] ?? ''),
                'user_id' => (int) $row['user_id'],
                'from' => (int) ($row['date_from'] ?? 0),
                'to' => (int) ($row['date_to'] ?? 0),
                // note of the booking (core field "message"), '' if none
                'message' => trim((string) ($row['message'] ?? '')),
            ];
        }
        usort($result, static fn(array $a, array $b) => [$a['from'], $a['object']] <=> [$b['from'], $b['object']]);
        return $result;
    }

    /** "13:30 - 13:50" like the core reservation list; '' without time (pool without schedule). */
    public static function formatSlot(int $from, int $to): string
    {
        if ($from <= 0) {
            return '';
        }
        return \ilDatePresentation::formatPeriod(
            new \ilDateTime($from, IL_CAL_UNIX),
            new \ilDateTime($to + 1, IL_CAL_UNIX)
        );
    }

    /** @return list<array<string, mixed>> */
    private function objects(): array
    {
        return $this->objects ??= array_values(array_filter(
            \ilBookingObject::getList($this->objId),
            fn(array $o) => $this->objectIds === [] || in_array((int) $o['booking_object_id'], $this->objectIds, true)
        ));
    }
}
