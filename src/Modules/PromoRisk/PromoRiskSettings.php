<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk;

use SchoolAdministration\Config\Settings;

/**
 * Installation-wide settings of the module "Gefährdung der Versetzung"
 * (plugin settings, prefix "pr_"): retention after the conference date,
 * switchable like every automatic deletion (user decision 2026-12-16).
 */
final class PromoRiskSettings
{
    private const DEFAULTS = [
        'pr_keep_on' => '1',
        'pr_keep_days' => '365',
    ];

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    public function keepOn(): bool
    {
        return $this->settings->get('pr_keep_on', self::DEFAULTS['pr_keep_on']) === '1';
    }

    /** An entry with its levels and letters is deleted this many days after its conference date. */
    public function keepDays(): int
    {
        return max(1, (int) $this->settings->get('pr_keep_days', self::DEFAULTS['pr_keep_days']));
    }

    public function save(bool $keepOn, int $keepDays): void
    {
        $this->settings->set('pr_keep_on', $keepOn ? '1' : '0');
        $this->settings->set('pr_keep_days', (string) max(1, $keepDays));
    }
}
