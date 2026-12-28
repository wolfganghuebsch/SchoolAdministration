<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * Texts of an education programme for the letter (table xsa_pr_track_text):
 * "Bildungsgang (im Brief)", e.g. "Beruflichen Gymnasiums Wirtschaft", and
 * "Kombination" (the subject combination). Empty until the administration
 * enters them.
 */
final class TrackTexts
{
    public const TABLE = 'xsa_pr_track_text';
    public const KEYS = ['track_name', 'combination'];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array<string, string> key => text */
    public function forTrack(int $trackId): array
    {
        $texts = array_fill_keys(self::KEYS, '');
        $set = $this->db->queryF('SELECT text_key, content FROM ' . self::TABLE . ' WHERE track_id = %s', ['integer'], [$trackId]);
        while ($row = $this->db->fetchAssoc($set)) {
            if (in_array($row['text_key'], self::KEYS, true)) {
                $texts[(string) $row['text_key']] = (string) $row['content'];
            }
        }
        return $texts;
    }

    /** @param array<string, string> $texts */
    public function save(int $trackId, array $texts): void
    {
        foreach (self::KEYS as $key) {
            $this->db->replace(
                self::TABLE,
                ['track_id' => ['integer', $trackId], 'text_key' => ['text', $key]],
                ['content' => ['text', mb_substr(trim((string) ($texts[$key] ?? '')), 0, 255)]]
            );
        }
    }

    public function delete(int $trackId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE track_id = %s', ['integer'], [$trackId]);
    }
}
