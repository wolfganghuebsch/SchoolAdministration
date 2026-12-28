<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * Stores DaySettings in xsa_tcd_day (one row per entry).
 */
final class DaySettingsRepository
{
    private const TABLE = 'xsa_tcd_day';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): DaySettings
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        if (!$row) {
            return new DaySettings($entryId, inviteBy: self::defaultInviteBy(), audience: Audience::defaultFor($this->db, $entryId));
        }
        return new DaySettings(
            $entryId,
            (string) ($row['start_time'] ?: DaySettings::DEFAULT_START),
            (string) ($row['end_time'] ?: DaySettings::DEFAULT_END),
            $row['slot_minutes'] !== null ? (int) $row['slot_minutes'] : DaySettings::DEFAULT_SLOT_MINUTES,
            (string) ($row['reply_to'] ?? ''),
            (string) ($row['sender_name'] ?? ''),
            $row['reminder_days'] !== null ? (int) $row['reminder_days'] : DaySettings::DEFAULT_REMINDER_DAYS,
            [
                DaySettings::INVITATION => $row['inv_subject'] ?? null,
                DaySettings::REMINDER => $row['rem_subject'] ?? null,
                DaySettings::CONFIRMATION => $row['conf_subject'] ?? null,
                DaySettings::CANCELLATION => $row['canc_subject'] ?? null,
                DaySettings::INVITE => $row['invite_subject'] ?? null,
            ],
            [
                DaySettings::INVITATION => $row['inv_body'] ?? null,
                DaySettings::REMINDER => $row['rem_body'] ?? null,
                DaySettings::CONFIRMATION => $row['conf_body'] ?? null,
                DaySettings::CANCELLATION => $row['canc_body'] ?? null,
                DaySettings::INVITE => $row['invite_body'] ?? null,
            ],
            (string) ($row['template_sel'] ?? ''),
            (bool) ($row['notify_book'] ?? true),
            (bool) ($row['notify_cancel'] ?? true),
            (bool) ($row['notify_copy'] ?? true),
            (bool) ($row['notify_remind'] ?? true),
            (int) ($row['reminder_sent'] ?? 0),
            (string) ($row['salutation'] ?? ''),
            (bool) ($row['notify_owner'] ?? true),
            (string) ($row['invite_by'] ?? DaySettings::BY_LETTER),
            (string) ($row['audience'] ?? '')
        );
    }

    /** New days start with the default of the administration. */
    private static function defaultInviteBy(): string
    {
        return DaySettings::inviteBy((new \SchoolAdministration\Config\Settings())->get(DaySettings::INVITE_BY_SETTING));
    }

    public function save(DaySettings $s): void
    {
        $this->db->replace(
            self::TABLE,
            ['entry_id' => ['integer', $s->entryId]],
            [
                'start_time' => ['text', $s->start],
                'end_time' => ['text', $s->end],
                'slot_minutes' => ['integer', $s->slotMinutes],
                'reply_to' => ['text', $s->replyTo],
                'sender_name' => ['text', $s->senderName],
                'reminder_days' => ['integer', $s->reminderDays],
                'inv_subject' => ['text', $s->subjects[DaySettings::INVITATION]],
                'inv_body' => ['clob', $s->bodies[DaySettings::INVITATION]],
                'rem_subject' => ['text', $s->subjects[DaySettings::REMINDER]],
                'rem_body' => ['clob', $s->bodies[DaySettings::REMINDER]],
                'template_sel' => ['text', $s->templateSel],
                'conf_subject' => ['text', $s->subjects[DaySettings::CONFIRMATION]],
                'conf_body' => ['clob', $s->bodies[DaySettings::CONFIRMATION]],
                'canc_subject' => ['text', $s->subjects[DaySettings::CANCELLATION]],
                'canc_body' => ['clob', $s->bodies[DaySettings::CANCELLATION]],
                'notify_book' => ['integer', (int) $s->notifyBooking],
                'notify_cancel' => ['integer', (int) $s->notifyCancel],
                'notify_copy' => ['integer', (int) $s->notifyCopy],
                'notify_remind' => ['integer', (int) $s->notifyRemind],
                'reminder_sent' => ['integer', $s->reminderSent],
                'salutation' => ['text', $s->salutation],
                'notify_owner' => ['integer', (int) $s->notifyOwner],
                'invite_by' => ['text', $s->inviteBy],
                'audience' => ['text', $s->audience],
                'invite_subject' => ['text', $s->subjects[DaySettings::INVITE]],
                'invite_body' => ['clob', $s->bodies[DaySettings::INVITE]],
            ]
        );
    }

    /** Copies the settings; own templates are copied by the caller (resource storage). */
    public function copy(int $fromEntryId, int $toEntryId, string $templateSel = ''): void
    {
        $s = $this->get($fromEntryId);
        $this->save(new DaySettings(
            $toEntryId,
            $s->start,
            $s->end,
            $s->slotMinutes,
            $s->replyTo,
            $s->senderName,
            $s->reminderDays,
            $s->subjects,
            $s->bodies,
            $templateSel,
            $s->notifyBooking,
            $s->notifyCancel,
            $s->notifyCopy,
            $s->notifyRemind,
            0,
            $s->salutation,
            $s->notifyOwner,
            $s->inviteBy,
            $s->audience
        ));
    }

    public function delete(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
