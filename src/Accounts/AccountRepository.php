<?php

declare(strict_types=1);

namespace SchoolAdministration\Accounts;

/**
 * Mapping of every ILIAS account the plugin created ("account") or took
 * over from a code registration into the group of a day ("code") or
 * found by "Refresh from the database" ("found"):
 * usr_id -> object, entry, letter (recipient key), company. Only users in
 * this table are listed or deleted by the plugin.
 */
final class AccountRepository
{
    public const ORIGIN_ACCOUNT = 'account';
    public const ORIGIN_CODE = 'code';
    /** Existing account with the scheme of the plugin, taken over from "Refresh from the database". */
    public const ORIGIN_FOUND = 'found';
    private const TABLE = 'xsa_account';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public function add(int $usrId, int $objId, int $entryId, ?string $key, string $label, string $origin): void
    {
        $this->db->replace(self::TABLE, ['usr_id' => ['integer', $usrId]], [
            'obj_id' => ['integer', $objId],
            'entry_id' => ['integer', $entryId],
            'recipient_key' => ['text', $key !== null ? AccountSync::storedKey($key) : null],
            'label' => ['text', mb_substr($label, 0, 255)],
            'origin' => ['text', $origin],
            'created' => ['integer', time()],
        ]);
    }

    /** @return array<int, array{usr_id: int, obj_id: int, entry_id: int, recipient_key: ?string, label: string, origin: string, created: int}> */
    public function byEntry(int $entryId): array
    {
        return $this->rows('WHERE entry_id = ' . $this->db->quote($entryId, 'integer'));
    }

    /** @return array<int, array{usr_id: int, obj_id: int, entry_id: int, recipient_key: ?string, label: string, origin: string, created: int}> */
    public function all(): array
    {
        return $this->rows('');
    }

    /** @return array<string, int> recipient key => usr_id of the pre-created accounts of an entry */
    public function accountsByKey(int $entryId): array
    {
        $result = [];
        foreach ($this->byEntry($entryId) as $usrId => $row) {
            if ($row['origin'] === self::ORIGIN_ACCOUNT && $row['recipient_key'] !== null && $row['recipient_key'] !== '') {
                $result[$row['recipient_key']] = $usrId;
            }
        }
        return $result;
    }

    /** Company shown in the plugin lists (after the letter data changed). */
    public function updateLabel(int $usrId, string $label): void
    {
        $this->db->update(self::TABLE, ['label' => ['text', mb_substr($label, 0, 255)]], ['usr_id' => ['integer', $usrId]]);
    }

    /** @param list<int> $usrIds */
    public function delete(array $usrIds): void
    {
        if ($usrIds !== []) {
            $this->db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE ' . $this->db->in('usr_id', $usrIds, false, 'integer'));
        }
    }

    private function rows(string $where): array
    {
        $set = $this->db->query('SELECT * FROM ' . self::TABLE . ' ' . $where . ' ORDER BY label, usr_id');
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $rows[(int) $row['usr_id']] = [
                'usr_id' => (int) $row['usr_id'],
                'obj_id' => (int) $row['obj_id'],
                'entry_id' => (int) $row['entry_id'],
                'recipient_key' => $row['recipient_key'] !== null ? (string) $row['recipient_key'] : null,
                'label' => (string) ($row['label'] ?? ''),
                'origin' => (string) $row['origin'],
                'created' => (int) $row['created'],
            ];
        }
        return $rows;
    }
}
