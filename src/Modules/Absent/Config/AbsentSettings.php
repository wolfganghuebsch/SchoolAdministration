<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Settings;

/** Installation-wide settings of the Absentismus module (plugin settings, prefix "abs_"). */
final class AbsentSettings
{
    private const DEFAULTS = [
        'abs_cron' => '1',
        'abs_draft_days' => '7',
        'abs_next_days' => '21',
        'abs_keep_case_days' => '365',
        'abs_keep_class_days' => '730',
        'abs_keep_on' => '1',
        'abs_roles_required' => '[]',
        'abs_roles_extra' => '[]',
        'abs_extra_see_all' => '0',
    ];

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    public function cronOn(): bool
    {
        return $this->settings->get('abs_cron', self::DEFAULTS['abs_cron']) === '1';
    }

    /** Days between reminders about an open draft. */
    public function draftDays(): int
    {
        return $this->int('abs_draft_days');
    }

    /** Days after "sent" until "next stage?" (default of the stages). */
    public function nextDays(): int
    {
        return $this->int('abs_next_days');
    }

    /** Case data are deleted this many days after "Abgeschlossen". */
    /** Automatic deletion (cases, classes, class master data) can be switched off (user decision 2026-12-16). */
    public function keepOn(): bool
    {
        return $this->settings->get('abs_keep_on', '1') === '1';
    }

    public function keepCaseDays(): int
    {
        return $this->int('abs_keep_case_days');
    }

    /** Classes without activity are deleted with all data after this many days. */
    public function keepClassDays(): int
    {
        return $this->int('abs_keep_class_days');
    }

    /** @return list<int> a user needs ALL of these roles */
    public function requiredRoles(): array
    {
        return $this->ids('abs_roles_required');
    }

    /** @return list<int> or ANY of these */
    public function extraRoles(): array
    {
        return $this->ids('abs_roles_extra');
    }

    /** Users with an additional role see all classes (not only their own). */
    public function extraSeeAll(): bool
    {
        return $this->settings->get('abs_extra_see_all', self::DEFAULTS['abs_extra_see_all']) === '1';
    }

    public function saveGeneral(bool $cron, int $draftDays, int $nextDays, int $keepCase, int $keepClass, bool $keepOn = true): void
    {
        $this->settings->set('abs_keep_on', $keepOn ? '1' : '0');
        $this->settings->set('abs_cron', $cron ? '1' : '0');
        $this->settings->set('abs_draft_days', (string) max(1, $draftDays));
        $this->settings->set('abs_next_days', (string) max(1, $nextDays));
        $this->settings->set('abs_keep_case_days', (string) max(1, $keepCase));
        $this->settings->set('abs_keep_class_days', (string) max(1, $keepClass));
    }

    /**
     * @param list<int> $required
     * @param list<int> $extra
     */
    public function saveAccess(array $required, array $extra, bool $extraSeeAll): void
    {
        $this->settings->set('abs_roles_required', (string) json_encode(array_values(array_unique(array_map('intval', $required)))));
        $this->settings->set('abs_roles_extra', (string) json_encode(array_values(array_unique(array_map('intval', $extra)))));
        $this->settings->set('abs_extra_see_all', $extraSeeAll ? '1' : '0');
    }

    /**
     * Role check of the module, on top of RBAC (never instead): a user with
     * ALL required roles, or with ANY additional role, passes; with no roles
     * set at all, everyone passes.
     *
     * @param list<int> $userRoles global roles of the user
     */
    public function rolesAllow(array $userRoles): bool
    {
        return self::rolesPass($this->requiredRoles(), $this->extraRoles(), $userRoles);
    }

    /**
     * @param list<int> $required
     * @param list<int> $extra
     * @param list<int> $userRoles
     */
    public static function rolesPass(array $required, array $extra, array $userRoles): bool
    {
        $userRoles = array_map('intval', $userRoles);
        if ($required === [] && $extra === []) {
            return true;
        }
        return ($required !== [] && array_diff($required, $userRoles) === [])
            || array_intersect($extra, $userRoles) !== [];
    }

    private function int(string $key): int
    {
        return max(1, (int) $this->settings->get($key, self::DEFAULTS[$key]));
    }

    /** @return list<int> */
    private function ids(string $key): array
    {
        $ids = json_decode($this->settings->get($key, self::DEFAULTS[$key]), true);
        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }
}
