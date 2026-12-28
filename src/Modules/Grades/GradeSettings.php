<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Config\Settings;

/**
 * Installation-wide defaults of the module "Notenabfrage" (plugin settings,
 * prefix "grd_"). A new grade query takes them; the class teacher may
 * change them in her query.
 */
final class GradeSettings
{
    public const AUDIENCE_CLASS = 'class';
    public const AUDIENCE_SUBJECT = 'subject';
    /** One object = one class: "all teachers" is the Kollegium of the class (the former value "all" reads as that). */
    public const AUDIENCES = [self::AUDIENCE_CLASS, self::AUDIENCE_SUBJECT];

    private const DEFAULTS = [
        'grd_audience' => self::AUDIENCE_SUBJECT,
        'grd_cron' => '1',
        'grd_remind_days' => '3',
        'grd_keep_days' => '180',
        'grd_keep_on' => '1',
    ];

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    /** Who is preselected to take part: class teachers, subject teachers or all teachers of the list. */
    public function audience(): string
    {
        $value = $this->settings->get('grd_audience', self::DEFAULTS['grd_audience']);
        return in_array($value, self::AUDIENCES, true) ? $value : self::DEFAULTS['grd_audience'];
    }

    public function cronOn(): bool
    {
        return $this->settings->get('grd_cron', self::DEFAULTS['grd_cron']) === '1';
    }

    /** The automatic reminder goes out this many days before the deadline. */
    public function remindDays(): int
    {
        return $this->int('grd_remind_days');
    }

    /** A query and its grades are deleted this many days after its deadline. */
    public function keepDays(): int
    {
        return $this->int('grd_keep_days');
    }


    /** Automatic deletion can be switched off (user decision 2026-12-16). */
    public function keepOn(): bool
    {
        return $this->settings->get('grd_keep_on', self::DEFAULTS['grd_keep_on']) === '1';
    }

    public function save(string $audience, bool $cron, int $remindDays, int $keepDays, bool $keepOn = true): void
    {
        $this->settings->set('grd_keep_on', $keepOn ? '1' : '0');
        $this->settings->set('grd_audience', in_array($audience, self::AUDIENCES, true) ? $audience : self::DEFAULTS['grd_audience']);
        $this->settings->set('grd_cron', $cron ? '1' : '0');
        $this->settings->set('grd_remind_days', (string) max(1, $remindDays));
        $this->settings->set('grd_keep_days', (string) max(1, $keepDays));
    }

    private function int(string $key): int
    {
        return max(1, (int) $this->settings->get($key, self::DEFAULTS[$key]));
    }
}
