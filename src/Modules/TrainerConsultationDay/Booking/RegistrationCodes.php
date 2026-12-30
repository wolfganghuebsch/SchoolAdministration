<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * One single-use ILIAS registration code (core ilRegistrationCode, table
 * reg_registration_codes) per letter, i.e. per recipient of the "one
 * letter per" column. The code gives the company role and the member role
 * of the group of the consultation day, so a trainer who registers with it
 * is a member at once. The plugin only stores recipient <-> code id
 * (xsa_tcd_reg_code); code and "used" are read live from ILIAS.
 */
final class RegistrationCodes implements CodeStore
{
    private const TABLE = 'xsa_tcd_reg_code';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * @return array<string, array{label: string, code_id: int, code: string, used: bool, generated: int}> recipient key => code
     */
    public function getAll(int $entryId): array
    {
        $set = $this->db->queryF('SELECT recipient_key, label, code_id FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $rows[(string) $row['recipient_key']] = ['label' => (string) ($row['label'] ?? ''), 'code_id' => (int) $row['code_id']];
        }
        if ($rows === []) {
            return [];
        }
        $codes = [];
        foreach (\ilRegistrationCode::loadCodesByIds(array_column($rows, 'code_id')) as $c) {
            $codes[(int) $c['code_id']] = $c;
        }
        $result = [];
        foreach ($rows as $key => $row) {
            $c = $codes[$row['code_id']] ?? null;
            if ($c === null) {
                // deleted in the ILIAS administration: missing again
                continue;
            }
            $result[$key] = $row + ['code' => (string) $c['code'], 'used' => (int) ($c['used'] ?? 0) > 0, 'generated' => (int) ($c['generated_on'] ?? 0)];
        }
        return $result;
    }

    /** @return array<string, int> recipient key => time the code was used (only used ones) */
    public function usedAt(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT c.recipient_key, r.used FROM ' . self::TABLE . ' c JOIN reg_registration_codes r ON r.code_id = c.code_id WHERE c.entry_id = %s AND r.used > 0',
            ['integer'],
            [$entryId]
        );
        $result = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $result[(string) $row['recipient_key']] = (int) $row['used'];
        }
        return $result;
    }

    /** Label of the code in the lists (after the letter data changed). */
    public function updateLabel(int $entryId, string $key, string $label): void
    {
        $this->db->manipulateF(
            'UPDATE ' . self::TABLE . ' SET label = %s WHERE entry_id = %s AND recipient_key = %s',
            ['text', 'integer', 'text'],
            [mb_substr($label, 0, 255), $entryId, $key]
        );
    }

    /** @return array<string, string> recipient key => code */
    public function codes(int $entryId): array
    {
        return array_map(static fn(array $c) => $c['code'], $this->getAll($entryId));
    }

    /** @return list<string> recipient keys that have a code */
    public function existingKeys(int $entryId): array
    {
        return array_map('strval', array_keys($this->getAll($entryId)));
    }

    /** One single-use core code for the letter (company role, group, access limit). */
    public function create(int $entryId, string $key, string $label, int $globalRole, array $localRoles, ?string $accessUntil): void
    {
        $codeId = \ilRegistrationCode::create(
            $globalRole,
            time(),
            $localRoles,
            $accessUntil !== null ? 'absolute' : null,
            $accessUntil,
            true,
            false
        );
        $this->db->replace(self::TABLE, [
            'entry_id' => ['integer', $entryId],
            'recipient_key' => ['text', CodeSync::storedKey($key)],
        ], [
            'label' => ['text', mb_substr($label, 0, 255)],
            'code_id' => ['integer', $codeId],
        ]);
    }

    /**
     * The end of the access moves with the day, for codes not used yet that
     * still have the end the plugin set. Core has no method to change a code.
     */
    public function moveAccess(int $entryId, ?string $oldUntil, ?string $newUntil): void
    {
        foreach ($this->getAll($entryId) as $code) {
            if (!$code['used'] && $oldUntil !== null && $newUntil !== null) {
                $this->db->manipulateF(
                    'UPDATE reg_registration_codes SET alimitdt = %s WHERE code_id = %s AND alimit = %s AND alimitdt = %s',
                    ['text', 'integer', 'text', 'text'],
                    [$newUntil, $code['code_id'], 'absolute', $oldUntil]
                );
            }
        }
    }

    /** Deletes the links and the codes that were never used (used codes stay in ILIAS). */
    public function deleteEntry(int $entryId): void
    {
        $unused = array_column(array_filter($this->getAll($entryId), static fn(array $c) => !$c['used']), 'code_id');
        if ($unused !== []) {
            \ilRegistrationCode::deleteCodes($unused);
        }
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
    }
}
