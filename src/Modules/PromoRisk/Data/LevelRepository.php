<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * The "Gefährdungsstufen" per education programme (table xsa_pr_level).
 * A programme without levels gets the defaults from the language file
 * the first time they are read (1 gefährdet, 2 stark gefährdet, 3 nicht
 * möglich); the administration may change everything.
 */
final class LevelRepository
{
    public const TABLE = 'xsa_pr_level';

    /** Defaults: code, lang key of the name, cross field. */
    private const DEFAULTS = [
        ['1', 'pr_level_default_1', 'Kreuz_gefaehrdet'],
        ['2', 'pr_level_default_2', 'Kreuz_stark_gefaehrdet'],
        ['3', 'pr_level_default_3', 'Kreuz_nicht_moeglich'],
    ];

    public function __construct(private readonly \ilDBInterface $db, private readonly ?\ilPlugin $plugin = null)
    {
    }

    /** @return list<RiskLevel> ordered by severity (first = mildest) */
    public function forTrack(int $trackId): array
    {
        $levels = $this->read($trackId);
        if ($levels === [] && $this->plugin !== null && !$this->isSaved($trackId)) {
            $this->save($trackId, $this->defaults());
            $levels = $this->read($trackId);
        }
        return $levels;
    }

    /** @return list<RiskLevel> the default levels (1 gefährdet, 2 stark gefährdet, 3 nicht möglich) */
    public function defaults(): array
    {
        $defaults = [];
        foreach (self::DEFAULTS as $i => [$code, $key, $cross]) {
            $defaults[] = new RiskLevel($code, $this->plugin?->txt($key) ?? $key, $cross, $i + 1);
        }
        return $defaults;
    }

    /** @param list<RiskLevel> $levels in the order of severity */
    public function save(int $trackId, array $levels): void
    {
        $this->delete($trackId);
        foreach (array_values($levels) as $i => $level) {
            $this->db->insert(self::TABLE, [
                'id' => ['integer', $this->db->nextId(self::TABLE)],
                'track_id' => ['integer', $trackId],
                'position' => ['integer', $i + 1],
                'code' => ['text', mb_substr($level->code, 0, 10)],
                'name' => ['text', mb_substr($level->name, 0, 100)],
                'cross_field' => ['text', mb_substr($level->crossField, 0, 100)],
            ]);
        }
        // an empty list stays empty: the defaults come only once
        (new \SchoolAdministration\Config\Settings())->set('pr_levels_saved_' . $trackId, '1');
    }

    public function delete(int $trackId): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE track_id = %s', ['integer'], [$trackId]);
    }

    private function isSaved(int $trackId): bool
    {
        return (new \SchoolAdministration\Config\Settings())->get('pr_levels_saved_' . $trackId, '0') === '1';
    }

    /** @return list<RiskLevel> */
    private function read(int $trackId): array
    {
        $set = $this->db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE track_id = %s ORDER BY position', ['integer'], [$trackId]);
        $levels = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $levels[] = new RiskLevel((string) $row['code'], (string) $row['name'], (string) ($row['cross_field'] ?? ''), (int) $row['position']);
        }
        return $levels;
    }
}
