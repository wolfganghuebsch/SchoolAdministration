<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * The small second plugin that shows the tab in groups. It is copied by hand
 * to its own folder, again after every update, which is easy to forget.
 */
final class TabPlugin
{
    private const NAME = 'SchoolAdministrationTab';

    /** The installed copy differs from the one that came with this version. */
    public static function isOutdated(): bool
    {
        $plugin = dirname(__DIR__, 2);
        return self::differs(
            $plugin . '/companion/vendor/' . self::NAME,
            // …/Services/Repository/RepositoryObject/SchoolAdministration
            dirname($plugin, 3) . '/UIComponent/UserInterfaceHook/' . self::NAME
        );
    }

    /** False also if one of the folders is not there: then there is nothing to compare. */
    public static function differs(string $shipped, string $installed): bool
    {
        if (!is_dir($shipped) || !is_dir($installed)) {
            return false;
        }
        foreach (glob($shipped . '/{*,classes/*}.php', GLOB_BRACE) ?: [] as $file) {
            $copy = $installed . substr($file, strlen($shipped));
            if (!is_file($copy) || self::content($file) !== self::content($copy)) {
                return true;
            }
        }
        return false;
    }

    /** Line ends may change on the way to a server. */
    private static function content(string $file): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($file));
    }
}
