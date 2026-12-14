<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Letters\XmlTemplate;

/**
 * Field mapping changed in the form but not saved yet: kept in the ILIAS
 * session so the page and the letter preview (own request, iframe) can
 * show it. Only previews use it; printing, mails and access always use
 * the saved mapping.
 */
final class MappingDraft
{
    /** Query parameter: show the draft (links of the preview). */
    public const PARAM = 'xsa_draft';
    private const SESSION = 'xsa_map_draft_';

    /** @param array<string, string> $map field key => column ('' = none) */
    public static function set(int $entryId, array $map, ?string $group, array $notes = []): void
    {
        \ilSession::set(self::SESSION . $entryId, json_encode(['map' => $map, 'group' => $group, 'notes' => $notes], JSON_THROW_ON_ERROR));
    }

    /** @return array{map: array<string, string>, group: ?string, notes: list<string>}|null */
    public static function get(int $entryId): ?array
    {
        $json = \ilSession::get(self::SESSION . $entryId);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['map'] ?? null)) {
            return null;
        }
        return [
            'map' => array_map('strval', $data['map']),
            'group' => is_string($data['group'] ?? null) ? $data['group'] : null,
            'notes' => array_values(array_map('strval', (array) ($data['notes'] ?? []))),
        ];
    }

    public static function clear(int $entryId): void
    {
        \ilSession::clear(self::SESSION . $entryId);
    }

    /** True if the request asks for the draft (and there is one). */
    public static function requested(int $entryId): bool
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        return $query->has(self::PARAM) && self::get($entryId) !== null;
    }

    /**
     * Saved mapping with the draft on top (fields of other templates stay).
     *
     * @param array{map: array<string, string>, group: ?string} $saved
     * @return array{map: array<string, string>, group: ?string}
     */
    public static function merge(array $saved, array $draft): array
    {
        $map = $saved['map'];
        foreach ($draft['map'] as $key => $column) {
            $map[XmlTemplate::key((string) $key)] = (string) $column;
        }
        return ['map' => $map, 'group' => $draft['group']];
    }
}
