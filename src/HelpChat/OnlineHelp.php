<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

/**
 * The help of ILIAS itself (Administration › Online-Hilfe): the packages
 * switched on there are learning modules outside the repository. ILIAS shows
 * them to everybody, so there is no right to check.
 */
final class OnlineHelp
{
    /** Address of a page of the package: it only opens in the help of ILIAS beside the page. */
    public const LINK = 'il-help:';

    /** @return list<int> object ids of the packages switched on */
    public static function moduleIds(): array
    {
        global $DIC;
        try {
            $modules = $DIC->help()->internal()->domain()->module();
            return array_values(array_filter(array_map(static fn(int $id): int => $modules->lookupModuleLmId($id), $modules->getActiveModules())));
        } catch (\Throwable $e) {
            \ilLoggerFactory::getRootLogger()->warning('SchoolAdministration: help of ILIAS not readable: ' . $e->getMessage());
            return [];
        }
    }

    /** ILIAS shows its help only to people who use it in German, and not if only the tooltips are switched on. */
    public static function isShown(): bool
    {
        global $DIC;
        try {
            return $DIC->help()->internal()->domain()->presentation()->showTool();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The package writes names of the main menu as [menu item="…"/], ILIAS
     * puts in what they are called here. Names it does not know are dropped.
     *
     * @param list<string> $texts
     * @return list<string>
     */
    public static function withMenuNames(array $texts): array
    {
        if (preg_grep('/\[menu\b/i', $texts) === []) {
            return $texts;
        }
        try {
            $names = new class () extends \ilHelpGUI {
                public function fill(string $text): string
                {
                    return $this->replaceMenuItemTags($text);
                }
            };
            $texts = array_map(static fn(string $t): string => stripos($t, '[menu') === false ? $t
                : html_entity_decode((string) preg_replace('~</?strong>~', '**', $names->fill($t)), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $texts);
        } catch (\Throwable $e) {
            \ilLoggerFactory::getRootLogger()->warning('SchoolAdministration: menu names of the help of ILIAS missing: ' . $e->getMessage());
        }
        return array_map(static fn(string $t): string => (string) preg_replace('~\[menu\b[^\]]*\]~i', '', $t), $texts);
    }
}
