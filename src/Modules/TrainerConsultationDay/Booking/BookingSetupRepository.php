<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/** Table xsa_tcd_booking: one row per entry. */
final class BookingSetupRepository
{
    private const TABLE = 'xsa_tcd_booking';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function get(int $entryId): BookingSetup
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]));
        if (!$row) {
            return new BookingSetup($entryId);
        }
        return new BookingSetup(
            $entryId,
            (int) $row['cat_ref_id'],
            (int) $row['grp_ref_id'],
            (int) $row['pool_ref_id'],
            (string) ($row['login_target'] ?? ''),
            (string) ($row['access_mode'] ?? BookingSetup::ACCESS_ACCOUNTS),
            (int) ($row['max_bookings'] ?? BookingSetup::DEFAULT_MAX_BOOKINGS)
        );
    }

    public function save(BookingSetup $setup): void
    {
        $this->db->replace(self::TABLE, ['entry_id' => ['integer', $setup->entryId]], [
            'cat_ref_id' => ['integer', $setup->catRefId],
            'grp_ref_id' => ['integer', $setup->grpRefId],
            'pool_ref_id' => ['integer', $setup->poolRefId],
            'login_target' => ['text', $setup->loginTarget],
            'access_mode' => ['text', $setup->accessMode],
            'max_bookings' => ['integer', $setup->maxBookings],
        ]);
    }

    public function delete(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
