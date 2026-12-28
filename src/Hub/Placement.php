<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\Settings;

/**
 * Where teachers make a new object (user decision 2026-12-26): only with the
 * tab of groups and courses, only in the repository, or both. Existing
 * objects are never touched. The repository half is the setting of ILIAS
 * itself (Administration › Repository › Modules, "Enable creation"), so both
 * pages always say the same; only the tab half is stored by the plugin.
 */
final class Placement
{
    public const TAB = 'tab';
    public const REPOSITORY = 'repository';
    public const BOTH = 'both';

    /** Setting of the plugin: the tab is shown; missing (updated from an older version) = shown. */
    public const SETTING_TAB = 'class_tab';
    /** Setting of ILIAS (module "common"): "1" = objects of the type cannot be made in the repository. */
    private const CORE_DISABLED = 'obj_dis_creation_' . \ilSchoolAdministrationPlugin::ID;

    public function __construct(private readonly \ilSetting $ilias, private readonly Settings $settings)
    {
    }

    public static function instance(): self
    {
        global $DIC;
        return new self($DIC->settings(), new Settings());
    }

    public function hasTab(): bool
    {
        return $this->settings->getBool(self::SETTING_TAB, true);
    }

    public function inRepository(): bool
    {
        return !(bool) $this->ilias->get(self::CORE_DISABLED, '0');
    }

    /** One of the constants; null: neither, only possible when ILIAS switches the creation off besides. */
    public function current(): ?string
    {
        return match (true) {
            $this->hasTab() && $this->inRepository() => self::BOTH,
            $this->hasTab() => self::TAB,
            $this->inRepository() => self::REPOSITORY,
            default => null,
        };
    }

    public function save(string $placement): void
    {
        if (!in_array($placement, [self::TAB, self::REPOSITORY, self::BOTH], true)) {
            return;
        }
        $this->settings->setBool(self::SETTING_TAB, $placement !== self::REPOSITORY);
        $this->ilias->set(self::CORE_DISABLED, $placement === self::TAB ? '1' : '0');
    }
}
