<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;

/**
 * List of all available modules. Register new modules here.
 */
final class ModuleRegistry
{
    /** @var array<string, class-string<ModuleInterface>> */
    private const MODULES = [
        'trainerday' => TrainerConsultationDayModule::class,
    ];

    public static function get(string $id, \ilPlugin $plugin): ModuleInterface
    {
        $class = self::MODULES[$id] ?? self::MODULES['trainerday'];
        return new $class($plugin);
    }

    /** @return list<ModuleInterface> */
    public static function all(\ilPlugin $plugin): array
    {
        return array_map(static fn(string $class) => new $class($plugin), array_values(self::MODULES));
    }

    /** @return list<string> IDs of all modules */
    public static function ids(): array
    {
        return array_keys(self::MODULES);
    }

    /** Modules can be switched off in the plugin configuration; all are on by default. */
    public static function isEnabled(string $id, ?Settings $settings = null): bool
    {
        $settings ??= new Settings();
        return !in_array($id, json_decode($settings->get('modules_disabled', '[]'), true) ?: [], true);
    }

    /** @param list<string> $enabledIds */
    public static function saveEnabled(array $enabledIds, ?Settings $settings = null): void
    {
        $settings ??= new Settings();
        $disabled = array_values(array_diff(self::ids(), $enabledIds));
        $settings->set('modules_disabled', (string) json_encode($disabled));
    }

    /**
     * Enabled modules for the object settings. The module an object
     * already uses stays selectable even if it was switched off.
     *
     * @return array<string, string> ID => display name
     */
    public static function getOptions(\ilPlugin $plugin, ?string $current = null): array
    {
        $options = [];
        foreach (self::MODULES as $id => $class) {
            if ($id === $current || self::isEnabled($id)) {
                $options[$id] = $plugin->txt((new $class($plugin))->getTitleLangKey());
            }
        }
        return $options;
    }
}
