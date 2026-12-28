<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

/** Sent state of the booking mails (xsa_tcd_notice) and reminders (xsa_tcd_reminder). */
final class NoticeRepository
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<int, array{booked: int, cancel: int}> rsv id => state */
    public function notices(int $entryId): array
    {
        $result = $this->db->queryF('SELECT * FROM xsa_tcd_notice WHERE entry_id = %s', ['integer'], [$entryId]);
        $states = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $states[(int) $row['rsv_id']] = ['booked' => (int) $row['booked_sent'], 'cancel' => (int) $row['cancel_sent']];
        }
        return $states;
    }

    public function save(int $rsvId, int $entryId, int $booked, int $cancel): void
    {
        $this->db->replace('xsa_tcd_notice', ['rsv_id' => ['integer', $rsvId]], [
            'entry_id' => ['integer', $entryId],
            'booked_sent' => ['integer', $booked],
            'cancel_sent' => ['integer', $cancel],
        ]);
    }

    /** @return array<int, true> user ids already reminded */
    public function reminded(int $entryId): array
    {
        $result = $this->db->queryF('SELECT user_id FROM xsa_tcd_reminder WHERE entry_id = %s', ['integer'], [$entryId]);
        $users = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $users[(int) $row['user_id']] = true;
        }
        return $users;
    }

    public function markReminded(int $entryId, int $userId): void
    {
        $this->db->replace('xsa_tcd_reminder', [
            'entry_id' => ['integer', $entryId],
            'user_id' => ['integer', $userId],
        ], ['sent' => ['integer', time()]]);
    }

    /** The day has another date: everybody is reminded again. */
    public function forgetReminded(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_reminder WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    public function deleteEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_notice WHERE entry_id = %s', ['integer'], [$entryId]);
        $this->db->manipulateF('DELETE FROM xsa_tcd_reminder WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
