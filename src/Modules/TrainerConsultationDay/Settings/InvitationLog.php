<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * Who got the invitation by e-mail (one row per invitation, written right
 * after the mail was sent), so nobody gets it twice by accident and the
 * rest can be sent later. No address is stored.
 */
final class InvitationLog
{
    private const TABLE = 'xsa_tcd_invited';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** The recipient keys are long and may differ only in case: stored as a hash. */
    public static function hash(string $key): string
    {
        return sha1($key);
    }

    /** @return array<string, int> hash of the recipient key => unix time */
    public function get(int $entryId): array
    {
        $set = $this->db->queryF('SELECT letter_hash, sent_at FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $sent = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $sent[(string) $row['letter_hash']] = (int) $row['sent_at'];
        }
        return $sent;
    }

    public function add(int $entryId, string $key): void
    {
        $this->db->replace(
            self::TABLE,
            ['entry_id' => ['integer', $entryId], 'letter_hash' => ['text', self::hash($key)]],
            ['sent_at' => ['integer', time()]]
        );
    }

    public function delete(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
