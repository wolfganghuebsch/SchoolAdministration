<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * Settings of one trainer consultation day (one object).
 *
 * Mail texts that are null have not been saved yet; the GUI then shows the
 * defaults from the language files.
 */
final class DaySettings
{
    public const DEFAULT_START = '13:30';
    public const DEFAULT_END = '16:30';
    public const DEFAULT_SLOT_MINUTES = 20;
    public const DEFAULT_REMINDER_DAYS = 1;

    /**
     * The reminder mail to companies without a booking ("Erinnerungsmail",
     * sent by hand from the overview). Internal id "invitation" (stored as
     * inv_subject / inv_body).
     */
    public const INVITATION = 'invitation';
    public const REMINDER = 'reminder';
    /** Booking confirmation and cancellation confirmation (booking mails). */
    public const CONFIRMATION = 'confirmation';
    public const CANCELLATION = 'cancellation';
    public const MAILS = [self::INVITATION, self::REMINDER, self::CONFIRMATION, self::CANCELLATION];

    /** The invitation by e-mail (step 4); its text is edited there, not under "Mails". */
    public const INVITE = 'invite';
    /** How the companies are invited (user decision 2026-12-25). */
    public const BY_LETTER = 'letter';
    public const BY_MAIL = 'mail';
    /** Default for new days (administration, Modules › consultation day › Defaults). */
    public const INVITE_BY_SETTING = 'tcd_invite_by';

    /** Placeholders of the booking mails (confirmation, cancellation, reminder). */
    public const BOOKING_PLACEHOLDERS = ['Datum', 'Uhrzeit', 'Team', 'Lehrkräfte', 'Raum', 'Link', 'Betrieb', 'Name', 'Antwortadresse'];
    /** Only in the reminder: all own appointments, one per line. */
    public const REMINDER_LIST_PLACEHOLDER = 'Termine';

    /** Placeholders available in both e-mails. */
    public const MAIL_PLACEHOLDERS = [
        'Anrede-Brief',
        'Betrieb',
        'Sprechtag-Datum',
        'Registrierungscode',
        'Registrierungslink',
        'Login-Adresse',
        'Benutzername',
        'AZUBIS_ANFANG',
        'AZUBIS_ENDE',
    ];


    public function __construct(
        public readonly int $entryId,
        public string $start = self::DEFAULT_START,
        public string $end = self::DEFAULT_END,
        public int $slotMinutes = self::DEFAULT_SLOT_MINUTES,
        public string $replyTo = '',
        public string $senderName = '',
        public int $reminderDays = self::DEFAULT_REMINDER_DAYS,
        /** @var array<string, string|null> mail => subject */
        public array $subjects = [self::INVITATION => null, self::REMINDER => null, self::CONFIRMATION => null, self::CANCELLATION => null],
        /** @var array<string, string|null> mail => body */
        public array $bodies = [self::INVITATION => null, self::REMINDER => null, self::CONFIRMATION => null, self::CANCELLATION => null],
        /** Chosen letter template: "school:<id>" (administration) or "own:<id>" (entry), '' = default. */
        public string $templateSel = '',
        /** Booking mails: confirmation, cancellation, copy to the teachers of the team, reminder. */
        public bool $notifyBooking = true,
        public bool $notifyCancel = true,
        public bool $notifyCopy = true,
        public bool $notifyRemind = true,
        /** When the reminder mail was sent last (unix time, 0 = never). */
        public int $reminderSent = 0,
        /** Neutral salutation of this day, '' = the one of the administration. */
        public string $salutation = '',
        /** The owner (creator) of the object gets a copy of booking and cancellation confirmations. */
        public bool $notifyOwner = true,
        public string $inviteBy = self::BY_LETTER,
        /** Who is invited, see Audience. */
        public string $audience = Audience::COMPANIES
    ) {
        foreach (self::MAILS as $mail) {
            $this->subjects[$mail] ??= null;
            $this->bodies[$mail] ??= null;
        }
        $this->subjects[self::INVITE] ??= null;
        $this->bodies[self::INVITE] ??= null;
        $this->inviteBy = self::inviteBy($this->inviteBy);
        $this->audience = Audience::normalize($this->audience);
    }

    public static function inviteBy(string $value): string
    {
        return $value === self::BY_MAIL ? self::BY_MAIL : self::BY_LETTER;
    }

    public function byMail(): bool
    {
        return $this->inviteBy === self::BY_MAIL;
    }

    public function forParents(): bool
    {
        return Audience::isParents($this->audience);
    }

    /** The reminder is sent: switched on and at least 1 day before. */
    public function remindsBefore(): int
    {
        return $this->notifyRemind && $this->reminderDays > 0 ? $this->reminderDays : 0;
    }

    /** Number of appointments per team between start and end. */
    public function getSlotCount(): int
    {
        $minutes = self::toMinutes($this->end) - self::toMinutes($this->start);
        return $this->slotMinutes > 0 && $minutes > 0 ? intdiv($minutes, $this->slotMinutes) : 0;
    }

    public static function toMinutes(string $time): int
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');
        return (int) $h * 60 + (int) $m;
    }

    public static function isValidTime(string $time): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time);
    }

    public static function isValidEmail(string $value): bool
    {
        return $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }
}
