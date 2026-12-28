<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Data;

use SchoolAdministration\Config\Settings;

/**
 * The first content of the module, made once (names from the language of
 * the administrator): the scales "Schulnoten" (1 … 6) and "Punkte"
 * (15 … 0). Templates are only the teachers' own (user decision
 * 2026-12-16). Everything is editable and deletable; deleted defaults do
 * not come back.
 */
final class GradeDefaults
{
    private const FLAG = 'grd_seeded';

    public static function ensure(\ilDBInterface $db, \ilPlugin $plugin, Settings $settings = new Settings()): void
    {
        if ($settings->get(self::FLAG) === '1') {
            return;
        }
        $settings->set(self::FLAG, '1');
        $scales = new ScaleRepository($db);
        if ($scales->all() !== []) {
            return;
        }
        $scales->save(new GradeScale(0, $plugin->txt('grd_default_scale_grades'), self::schoolGrades()));
        $scales->save(new GradeScale(0, $plugin->txt('grd_default_scale_points'), self::points()));
    }

    /** @return list<array{0: string, 1: float}> 1 … 6 (no + and -: they cannot be averaged, user decision 2026-12-16) */
    public static function schoolGrades(): array
    {
        return array_map(static fn(int $g): array => [(string) $g, (float) $g], range(1, 6));
    }

    /** @return list<array{0: string, 1: float}> 15 … 0 */
    public static function points(): array
    {
        return array_map(static fn(int $p): array => [(string) $p, (float) $p], range(15, 0));
    }
}
