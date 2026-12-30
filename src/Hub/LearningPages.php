<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

/**
 * Calls a public method of the plugin LearningPageAssistant. Without that
 * plugin, or with one that is off, lacks the method or fails, the answer is
 * null. What comes back is never trusted: the caller checks it.
 */
final class LearningPages
{
    public const PLUGIN = 'LearningPageAssistant';

    /** @param list<mixed> $args */
    public static function call(string $method, array $args = []): mixed
    {
        global $DIC;
        try {
            foreach ($DIC['component.repository']->getPlugins() as $info) {
                if ($info->getName() !== self::PLUGIN) {
                    continue;
                }
                $plugin = $info->isActive() ? $DIC['component.factory']->getPlugin($info->getId()) : null;
                return $plugin !== null && is_callable([$plugin, $method]) ? $plugin->$method(...$args) : null;
            }
        } catch (\Throwable $e) {
            \ilLoggerFactory::getRootLogger()->warning('SchoolAdministration: ' . self::PLUGIN . '::' . $method . ' failed: ' . $e->getMessage());
        }
        return null;
    }
}
