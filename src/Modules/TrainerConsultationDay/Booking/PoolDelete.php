<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;

/**
 * "Delete booking pool": the pool goes to the ILIAS trash, the setup
 * forgets it and the teams forget their booking objects. Group, access
 * mode, accounts, codes and letters stay. The next "Create" builds a new
 * pool from the current teams and times.
 */
final class PoolDelete
{
    /**
     * @param list<Team> $teams
     * @return list<Team> teams that changed (to be saved)
     */
    public static function forget(BookingSetup $setup, array $teams): array
    {
        $setup->poolRefId = 0;
        $changed = [];
        foreach ($teams as $team) {
            if ($team->bookObjId > 0) {
                $team->bookObjId = 0;
                $changed[] = $team;
            }
        }
        return $changed;
    }

    /**
     * Booked appointments per user, for the confirmation and the mails.
     *
     * @param list<array{user_id: int, object: string, from: int, to: int}> $reservations
     * @return array<int, list<array{object: string, from: int, to: int}>> user id => appointments
     */
    public static function byUser(array $reservations): array
    {
        $result = [];
        foreach ($reservations as $r) {
            $result[(int) $r['user_id']][] = ['object' => $r['object'], 'from' => $r['from'], 'to' => $r['to']];
        }
        ksort($result);
        return $result;
    }
}
