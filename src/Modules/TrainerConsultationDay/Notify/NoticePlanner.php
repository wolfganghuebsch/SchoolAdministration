<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

/**
 * Which booking and cancellation confirmations are due. Per reservation
 * the plugin remembers what was sent (0 = not yet, -1 = known without
 * mail, else time of the mail), so nothing is sent twice. A reservation
 * that is first seen already cancelled gets no mail; switched-off mails
 * are marked as known, so switching on later does not send old ones.
 */
final class NoticePlanner
{
    public const NOT_YET = 0;
    public const KNOWN = -1;

    /**
     * @param list<array{id: int, cancelled: bool}> $reservations
     * @param array<int, array{booked: int, cancel: int}> $notices rsv id => state
     * @return array{book: list<int>, cancel: list<int>, known: array<int, array{booked: int, cancel: int}>}
     *         book/cancel: mails to send now; known: states to store without mail
     */
    public static function plan(array $reservations, array $notices, bool $notifyBooking, bool $notifyCancel): array
    {
        $plan = ['book' => [], 'cancel' => [], 'known' => []];
        foreach ($reservations as $r) {
            $id = $r['id'];
            $state = $notices[$id] ?? null;
            if ($state === null) {
                if ($r['cancelled']) {
                    $plan['known'][$id] = ['booked' => self::KNOWN, 'cancel' => self::KNOWN];
                } elseif ($notifyBooking) {
                    $plan['book'][] = $id;
                } else {
                    $plan['known'][$id] = ['booked' => self::KNOWN, 'cancel' => self::NOT_YET];
                }
                continue;
            }
            if ($r['cancelled'] && $state['cancel'] === self::NOT_YET) {
                if ($notifyCancel) {
                    $plan['cancel'][] = $id;
                } else {
                    $plan['known'][$id] = ['booked' => $state['booked'], 'cancel' => self::KNOWN];
                }
            }
        }
        return $plan;
    }

    /**
     * The reminder is due: from $days days before the day (from $fromHour
     * o'clock) until the day before.
     */
    public static function reminderDue(?string $eventDate, int $days, string $today, int $hour, int $fromHour = 8): bool
    {
        if ($eventDate === null || $days <= 0 || $hour < $fromHour) {
            return false;
        }
        $start = date('Y-m-d', (int) strtotime($eventDate . ' -' . $days . ' days'));
        return $today >= $start && $today < $eventDate;
    }

    /**
     * Trainers who get the reminder now: with at least one appointment and
     * not reminded yet.
     *
     * @param array<int, list<mixed>> $appointmentsByUser user id => appointments
     * @param array<int, true> $reminded user ids already reminded
     * @return list<int>
     */
    public static function reminderRecipients(array $appointmentsByUser, array $reminded): array
    {
        $users = [];
        foreach ($appointmentsByUser as $userId => $appointments) {
            if ($appointments !== [] && !isset($reminded[$userId])) {
                $users[] = (int) $userId;
            }
        }
        sort($users);
        return $users;
    }
}
