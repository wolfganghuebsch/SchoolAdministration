<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObject;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\TeamText;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;

/**
 * Booking mails of one consultation day as ILIAS internal mails (core
 * ilMail with the system sender, like ilMailNotification); ILIAS forwards
 * them by e-mail according to each person's own mail settings.
 * - booking / cancellation confirmation to the trainer, copy to the
 *   teachers of the team (option),
 * - reminder before the day with all own appointments (once).
 * Bookings in the plugin view are confirmed at once; bookings in the core
 * pool list are found by the cron job (BookingMailsJob).
 */
final class BookingNotifier
{
    private DaySettings $settings;
    /** @var array<int, SlotObject> */
    private array $slots;
    /** @var array<int, array{team: Team, number: int}> team id => team */
    private array $teams = [];
    private NoticeRepository $notices;
    private TeamText $text;

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilPlugin $plugin,
        private readonly Entry $entry
    ) {
        $this->settings = (new DaySettingsRepository($db))->get($entry->id);
        $this->slots = (new SlotObjectRepository($db))->byObject($entry->id);
        foreach (TeamText::numbered((new TeamRepository($db))->getByEntry($entry->id)) as $number => $team) {
            $this->teams[$team->id] = ['team' => $team, 'number' => $number];
        }
        $this->notices = new NoticeRepository($db);
        $this->text = new TeamText($plugin);
    }

    /** Never lets a mail problem break booking or the cron job. */
    public static function quietly(callable $action): void
    {
        global $DIC;
        try {
            $action();
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa booking mail: ' . $e->getMessage());
        }
    }

    /** Right after a booking in the plugin view. */
    public function booked(int $rsvId): void
    {
        $sent = $this->settings->notifyBooking && $this->sendFor($rsvId, DaySettings::CONFIRMATION);
        $this->notices->save($rsvId, $this->entry->id, $sent ? time() : NoticePlanner::KNOWN, NoticePlanner::NOT_YET);
    }

    /** Right after a cancellation in the plugin view. */
    public function cancelled(int $rsvId): void
    {
        $state = $this->notices->notices($this->entry->id)[$rsvId] ?? ['booked' => NoticePlanner::KNOWN, 'cancel' => NoticePlanner::NOT_YET];
        if ($state['cancel'] !== NoticePlanner::NOT_YET) {
            return;
        }
        $sent = $this->settings->notifyCancel && $this->sendFor($rsvId, DaySettings::CANCELLATION);
        $this->notices->save($rsvId, $this->entry->id, $state['booked'], $sent ? time() : NoticePlanner::KNOWN);
    }

    /**
     * Cron: confirmations for bookings and cancellations in the core pool
     * list, then the reminder if it is due.
     *
     * @return int number of mails
     */
    public function run(): int
    {
        $count = 0;
        $states = $this->notices->notices($this->entry->id);
        $plan = NoticePlanner::plan($this->reservations(), $states, $this->settings->notifyBooking, $this->settings->notifyCancel);
        foreach ($plan['known'] as $id => $state) {
            $this->notices->save($id, $this->entry->id, $state['booked'], $state['cancel']);
        }
        foreach ($plan['book'] as $id) {
            $sent = $this->sendFor($id, DaySettings::CONFIRMATION);
            $this->notices->save($id, $this->entry->id, $sent ? time() : NoticePlanner::KNOWN, NoticePlanner::NOT_YET);
            $count += (int) $sent;
        }
        foreach ($plan['cancel'] as $id) {
            $sent = $this->sendFor($id, DaySettings::CANCELLATION);
            $this->notices->save($id, $this->entry->id, $states[$id]['booked'] ?? NoticePlanner::KNOWN, $sent ? time() : NoticePlanner::KNOWN);
            $count += (int) $sent;
        }
        if (NoticePlanner::reminderDue($this->entry->eventDate, $this->settings->remindsBefore(), date('Y-m-d'), (int) date('G'))) {
            $count += $this->remind();
        }
        return $count;
    }

    /** One reminder per trainer with all own appointments, never twice. */
    private function remind(): int
    {
        $byUser = [];
        foreach ($this->reservations() as $r) {
            if (!$r['cancelled'] && isset($this->slots[$r['object_id']])) {
                $byUser[$r['user_id']][] = $this->slots[$r['object_id']];
            }
        }
        $count = 0;
        foreach (NoticePlanner::reminderRecipients($byUser, $this->notices->reminded($this->entry->id)) as $userId) {
            $slots = $byUser[$userId];
            usort($slots, static fn(SlotObject $a, SlotObject $b) => [$a->from, $a->teamId] <=> [$b->from, $b->teamId]);
            $lines = array_map(fn(SlotObject $s) => '- ' . MailText::appointmentLine(
                $s->from . '–' . $s->to,
                $this->teamLabel($s->teamId),
                $this->room($s->teamId),
                $this->teachers($s->teamId)
            ), $slots);
            $values = $this->values($userId, $slots[0]) + [DaySettings::REMINDER_LIST_PLACEHOLDER => implode("\n", $lines)];
            // older reminder texts: [Termin] is the first appointment
            $values['Termin'] = $values['Uhrzeit'];
            if ($this->send($userId, [], DaySettings::REMINDER, $values)) {
                $count++;
            }
            // marked also if sending failed: never a second reminder
            $this->notices->markReminded($this->entry->id, $userId);
        }
        return $count;
    }

    private function sendFor(int $rsvId, string $mail): bool
    {
        $reservation = new \ilBookingReservation($rsvId);
        $slot = $this->slots[$reservation->getObjectId()] ?? null;
        if ($slot === null) {
            return false;
        }
        $copy = $this->settings->notifyCopy ? ($this->teams[$slot->teamId]['team']->userIds ?? []) : [];
        // the creator (owner) of the object, if wanted
        if ($this->settings->notifyOwner) {
            $copy[] = (int) \ilObject::_lookupOwner($this->entry->objId);
        }
        $copy = array_values(array_unique(array_filter($copy, static fn(int $id) => $id > 0 && $id !== $reservation->getUserId())));
        return $this->send($reservation->getUserId(), $copy, $mail, $this->values($reservation->getUserId(), $slot));
    }

    /** @param list<int> $copyTo */
    private function send(int $userId, array $copyTo, string $mail, array $values): bool
    {
        return Audience::within($this->settings->audience, fn(): bool => $this->sendNow($userId, $copyTo, $mail, $values));
    }

    /** @param list<int> $copyTo */
    private function sendNow(int $userId, array $copyTo, string $mail, array $values): bool
    {
        $login = (string) \ilObjUser::_lookupLogin($userId);
        if ($login === '' || \SchoolAdministration\Demo\Demo::isDemo($this->entry->objId)) {
            return false;
        }
        $cc = implode(',', array_filter(array_map(static fn(int $id) => (string) \ilObjUser::_lookupLogin($id), $copyTo), 'strlen'));
        $subject = $this->settings->subjects[$mail] ?? MailText::lineBreaks($this->plugin->txt('tcd_mail_default_' . $mail . '_subject'));
        $body = $this->settings->bodies[$mail] ?? MailText::lineBreaks($this->plugin->txt('tcd_mail_default_' . $mail . '_body'));
        $errors = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
            $login,
            $cc,
            '',
            MailText::fill($subject, $values),
            MailText::fill($body, $values),
            []
        );
        return $errors === [];
    }

    /** @return array<string, string> */
    private function values(int $userId, SlotObject $slot): array
    {
        $account = (new AccountRepository($this->db))->all()[$userId] ?? null;
        $replyTo = trim($this->settings->replyTo);
        $invited = $account !== null && $account['label'] !== '' ? $account['label'] : \ilObjUser::_lookupFullname($userId);
        return [
            'Datum' => $this->entry->eventDate !== null ? date('d.m.Y', (int) strtotime($this->entry->eventDate)) : '',
            'Uhrzeit' => $slot->from . '–' . $slot->to,
            'Team' => $this->teamLabel($slot->teamId),
            'Lehrkräfte' => $this->teachers($slot->teamId),
            'Raum' => $this->room($slot->teamId),
            'Link' => $this->link(),
            'Betrieb' => $invited,
            'Eltern' => $invited,
            'Name' => self::personName(
                (string) \ilObjUser::_lookupFullname($userId),
                (string) (\ilObjUser::_lookupName($userId)['firstname'] ?? ''),
                \SchoolAdministration\Accounts\IliasAccountStore::firstWord($this->settings->forParents())
            ),
            'Antwortadresse' => $replyTo !== '' ? $replyTo : '–',
            'Sprechtag-Datum' => $this->entry->eventDate !== null ? date('d.m.Y', (int) strtotime($this->entry->eventDate)) : '',
            'Anrede-Brief' => $this->plugin->txt('mail_salutation'),
            // [Ausbilder-Seite]: old name of [Login-Adresse], still filled
            'Login-Adresse' => PublicLinks::loginUrlForObject($this->entry->objId),
            'Ausbilder-Seite' => PublicLinks::loginUrlForObject($this->entry->objId),
        ];
    }

    private function teamLabel(int $teamId): string
    {
        $t = $this->teams[$teamId] ?? null;
        // short: the teachers are a placeholder of their own ([Lehrkräfte])
        return $t !== null ? $this->text->shortLabel($t['team'], $t['number']) : '';
    }

    /**
     * [Name]: the booking person's name from the ILIAS profile; "–" while it
     * is only the plugin's filler ("Betrieb" + company, profile skipped).
     */
    public static function personName(string $fullName, string $firstName, string $fillerWord): string
    {
        $fullName = trim($fullName);
        if ($fullName === '' || ($fillerWord !== '' && trim($firstName) === $fillerWord)) {
            return '–';
        }
        return $fullName;
    }

    private function teachers(int $teamId): string
    {
        $t = $this->teams[$teamId] ?? null;
        return $t !== null ? implode(', ', $this->text->teachers($t['team'])) : '';
    }

    private function room(int $teamId): string
    {
        return trim($this->teams[$teamId]['team']->room ?? '');
    }

    /** Permalink of the SchoolAdministration object (opens the booking view). */
    private function link(): string
    {
        PublicLinks::ensureHttpPath();
        foreach (\ilObject::_getAllReferences($this->entry->objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return \ilLink::_getStaticLink((int) $refId, 'xsa');
            }
        }
        return '';
    }

    /** @return list<array{id: int, user_id: int, object_id: int, cancelled: bool}> all reservations of the day's appointments */
    private function reservations(): array
    {
        $ids = array_keys($this->slots);
        if ($ids === []) {
            return [];
        }
        $list = \ilBookingReservation::getList($ids, 100000, 0, [])['data'] ?? [];
        $result = [];
        foreach ($list as $row) {
            $result[] = [
                'id' => (int) $row['booking_reservation_id'],
                'user_id' => (int) $row['user_id'],
                'object_id' => (int) $row['object_id'],
                'cancelled' => (int) ($row['status'] ?? 0) === \ilBookingReservation::STATUS_CANCELLED,
            ];
        }
        return $result;
    }

    /**
     * All consultation days whose pool may still get bookings or reminders
     * (date from 7 days ago on).
     *
     * @return list<Entry>
     */
    public static function activeEntries(\ilDBInterface $db): array
    {
        $result = $db->queryF(
            'SELECT e.id, e.obj_id FROM xsa_entry e JOIN xsa_tcd_booking b ON b.entry_id = e.id'
            . ' WHERE b.pool_ref_id > 0 AND e.event_date >= %s',
            ['date'],
            [date('Y-m-d', strtotime('-7 days'))]
        );
        $repo = new EntryRepository($db);
        $entries = [];
        while ($row = $db->fetchAssoc($result)) {
            $entry = $repo->get((int) $row['id'], (int) $row['obj_id']);
            // no mails for a SchoolAdministration object in the trash
            if ($entry !== null && \SchoolAdministration\Hub\TrashPurge::isAlive($entry->objId)) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }
}
