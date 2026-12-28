<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Config\Settings;

/**
 * The school administration program the class master data come from
 * (Administration › General › Schulverwaltungsprogramm, user decision
 * 2026-12-16). One program per school. Import for now only as a file
 * (Excel/CSV) read with the formats of the class master data; a direct
 * database connection to Untis comes later.
 */
final class SisSettings
{
    public const BBS_VERWALTUNG = 'bbsv';
    public const UNTIS = 'untis';
    public const PROGRAMS = [self::BBS_VERWALTUNG, self::UNTIS];
    public const IMPORT_FILE = 'file';

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    public function program(): string
    {
        $program = $this->settings->get('sis_program', self::BBS_VERWALTUNG);
        return in_array($program, self::PROGRAMS, true) ? $program : self::BBS_VERWALTUNG;
    }

    public function setProgram(string $program): void
    {
        $this->settings->set('sis_program', in_array($program, self::PROGRAMS, true) ? $program : self::BBS_VERWALTUNG);
    }

    /** How the data come in: for now always a file (Excel/CSV). */
    public function import(): string
    {
        return self::IMPORT_FILE;
    }

    public static function title(\ilPlugin $plugin, string $program): string
    {
        return $plugin->txt('sis_program_' . $program);
    }
}
