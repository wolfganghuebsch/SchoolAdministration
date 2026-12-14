<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * What "Create" / "Update" does with the appointment objects of the pool
 * (one booking object per team and time):
 * - create: team/time without object, in the order team, then time,
 * - update: object fits and has no reservation (texts are rewritten),
 * - keep: object fits and has a reservation (only texts are rewritten,
 *   the booking stays),
 * - remove: object no longer fits (team or time gone) and has no reservation,
 * - orphans: object no longer fits but has a reservation (stays, is reported).
 */
final class SlotSync
{
    /**
     * @param list<int> $teamIds teams in their order
     * @param list<string> $slots "13:30-14:00" (SlotPlan::slots)
     * @param list<SlotObject> $existing
     * @param callable(int): bool $hasReservation object id => has a reservation
     * @return array{create: list<array{team: int, from: string, to: string}>, update: list<SlotObject>, keep: list<SlotObject>, remove: list<SlotObject>, orphans: list<SlotObject>}
     */
    public static function plan(array $teamIds, array $slots, array $existing, callable $hasReservation): array
    {
        $wanted = [];
        foreach ($teamIds as $teamId) {
            foreach ($slots as $slot) {
                $wanted[$teamId . '|' . $slot] = true;
            }
        }
        $plan = ['create' => [], 'update' => [], 'keep' => [], 'remove' => [], 'orphans' => []];
        $found = [];
        foreach ($existing as $object) {
            $key = $object->teamId . '|' . $object->slot();
            $booked = $hasReservation($object->objectId);
            if (isset($wanted[$key]) && !isset($found[$key])) {
                $found[$key] = true;
                $plan[$booked ? 'keep' : 'update'][] = $object;
            } else {
                $plan[$booked ? 'orphans' : 'remove'][] = $object;
            }
        }
        foreach ($teamIds as $teamId) {
            foreach ($slots as $slot) {
                if (!isset($found[$teamId . '|' . $slot])) {
                    [$from, $to] = explode('-', $slot);
                    $plan['create'][] = ['team' => $teamId, 'from' => $from, 'to' => $to];
                }
            }
        }
        return $plan;
    }

    /**
     * "14:00–14:30 · Team 1": time first, so the core list (sorted by title)
     * reads like a timetable. Team and room are columns of the pool; only
     * when the columns could not be set up the room is added ("… · B1.11").
     */
    public static function title(string $teamLabel, string $from, string $to, string $roomFallback = ''): string
    {
        return implode(' · ', array_filter([$from . '–' . $to, trim($teamLabel), trim($roomFallback)], 'strlen'));
    }
}
