<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;

/**
 * Booking and cancelling for trainers in the plugin's booking view. Only
 * a simpler interface on the native pool without schedule: booking works
 * like ilBookingProcessWithoutScheduleGUI::confirmedBooking (free item,
 * no own reservation of that object, core BookingProcessManager::bookSingle),
 * cancelling like the core reservation list (status "cancelled"). Who may
 * book: members of the group of the day (the trainers, who cannot see the
 * pool itself) or users with read permission on the pool. Pool rule:
 * overall limit per user. Appointments that have started can be neither
 * booked nor cancelled.
 */
final class TrainerBooking
{
    public const OK = 'ok';
    public const NO_ACCESS = 'no_access';
    /** The user has this appointment already (e.g. "Book" sent twice): nothing is booked again. */
    public const ALREADY_MINE = 'already_mine';
    public const NOT_FREE = 'not_free';
    public const LIMIT = 'limit';
    public const TOO_LATE = 'too_late';

    /** @var array<int, SlotObject> object id => appointment */
    private array $objects;
    /** Reservation id of the last successful booking (for the confirmation mail). */
    public int $lastReservationId = 0;

    public function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly BookingSetup $setup,
        private readonly string $date
    ) {
        $this->objects = (new SlotObjectRepository($dic->database()))->byObject($setup->entryId);
    }

    /** Ref id of the pool (0 if there is none or it is an old pool with schedule). */
    public function poolRefId(): int
    {
        $pool = BookingPool::get($this->setup->poolRefId);
        return $pool !== null && !$pool->hasSchedule() ? $this->setup->poolRefId : 0;
    }

    public function mayBook(int $userId): bool
    {
        $ref = $this->poolRefId();
        if ($ref <= 0 || $userId <= 0 || $userId === ANONYMOUS_USER_ID) {
            return false;
        }
        return $this->isGroupMember($userId) || $this->dic->access()->checkAccessOfUser($userId, 'read', '', $ref);
    }

    /** Member (or admin) of the group of the day, which contains the pool. */
    private function isGroupMember(int $userId): bool
    {
        $grp = $this->setup->grpRefId;
        if ($grp <= 0 || !\ilObject::_exists($grp, true) || \ilObject::_isInTrash($grp)) {
            return false;
        }
        return \ilGroupParticipants::_getInstanceByObjId((int) \ilObject::_lookupObjId($grp))->isAssigned($userId);
    }

    /** @return array<int, SlotObject> object id => appointment */
    public function objects(): array
    {
        return $this->objects;
    }

    /**
     * Free appointments of a team.
     *
     * @return list<array{object_id: int, from: int, to: int}>
     */
    public function freeSlots(Team $team): array
    {
        if ($this->poolRefId() <= 0) {
            return [];
        }
        return FreeSlots::compute(
            array_values(array_filter($this->objects, static fn(SlotObject $o) => $o->teamId === $team->id)),
            $this->date,
            time(),
            static fn(int $id) => \ilBookingReservation::isObjectAvailableNoSchedule($id)
        );
    }

    /** Max. bookings per user (core setting of the pool), 0 = no limit. */
    public function limit(): int
    {
        $ref = $this->poolRefId();
        return $ref > 0 ? (int) (new \ilObjBookingPool($ref, true))->getOverallLimit() : 0;
    }

    /** Overall limit of the pool reached by the user (core setting "max. bookings per user"). */
    public function limitReached(int $userId): bool
    {
        $ref = $this->poolRefId();
        if ($ref <= 0) {
            return false;
        }
        $pool = new \ilObjBookingPool($ref, true);
        $limit = (int) $pool->getOverallLimit();
        return $limit > 0 && \ilBookingReservation::isBookingPoolLimitReachedByUser($userId, $pool->getId()) >= $limit;
    }

    /** Books one appointment object for the user through the core process. Returns one of the constants. */
    public function book(int $objectId, int $userId): string
    {
        $slot = $this->objects[$objectId] ?? null;
        if ($slot === null || !$this->mayBook($userId) || !$this->inPool($objectId)) {
            return self::NO_ACCESS;
        }
        // sent twice: the appointment is already the user's
        if (count(\ilBookingReservation::getObjectReservationForUser($objectId, $userId)) > 0) {
            return self::ALREADY_MINE;
        }
        if ($slot->startsAt($this->date) <= time()) {
            return self::TOO_LATE;
        }
        if ($this->limitReached($userId)) {
            return self::LIMIT;
        }
        if (!\ilBookingReservation::isObjectAvailableNoSchedule($objectId)) {
            return self::NOT_FREE;
        }
        $this->lastReservationId = $this->dic->bookingManager()->internal()->domain()->process()->bookSingle($objectId, $userId, $userId);
        return self::OK;
    }

    /** Cancels an own reservation in this pool, only before the appointment starts. */
    public function cancel(int $reservationId, int $userId): string
    {
        $reservation = new \ilBookingReservation($reservationId);
        $objectId = $reservation->getObjectId();
        if ($reservation->getUserId() !== $userId || !$this->inPool($objectId)
            || $reservation->getStatus() === \ilBookingReservation::STATUS_CANCELLED) {
            return self::NO_ACCESS;
        }
        $slot = $this->objects[$objectId] ?? null;
        if ($slot !== null && $slot->startsAt($this->date) <= time()) {
            return self::TOO_LATE;
        }
        $reservation->setStatus(\ilBookingReservation::STATUS_CANCELLED);
        $reservation->update();
        return self::OK;
    }

    /** The appointment of a reservation's object, null if unknown. */
    public function slotOf(int $objectId): ?SlotObject
    {
        return $this->objects[$objectId] ?? null;
    }

    private function inPool(int $objectId): bool
    {
        $poolObjId = (int) \ilObject::_lookupObjId($this->poolRefId());
        return $objectId > 0 && $poolObjId > 0 && \ilBookingObject::lookupPoolId($objectId) === $poolObjId;
    }
}
