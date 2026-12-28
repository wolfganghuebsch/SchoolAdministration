<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Module\ProtectedEntries;

/**
 * Which entries of an object a user sees: the same rule for the tab
 * "Inhalt" and for the lines in the ILIAS folder.
 */
final class EntryVisibility
{
    /**
     * Users with "write" see all entries; users with "read" only see the
     * entries relevant for them (frontend).
     *
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    public static function filter(array $entries, bool $write, int $userId, \ilPlugin $plugin): array
    {
        return array_values(array_filter($entries, static function (Entry $e) use ($write, $userId, $plugin): bool {
            $module = ModuleRegistry::get($e->module, $plugin);
            if ($write) {
                // modules with sensitive data decide per user, on top of "write"
                return !$module instanceof ProtectedEntries || $module->mayAccess($e, $userId);
            }
            return $e->online && ModuleRegistry::isEnabled($e->module) && !$module instanceof ProtectedEntries
                && $module->isRelevantFor($e, $userId);
        }));
    }

    /**
     * Entries that are not over, the next one first, those without a date last.
     *
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    public static function upcoming(array $entries, string $today): array
    {
        $upcoming = array_values(array_filter($entries, static fn(Entry $e): bool => $e->eventDate === null || $e->eventDate >= $today));
        usort($upcoming, static fn(Entry $a, Entry $b): int => [$a->eventDate === null, $a->eventDate, $a->title] <=> [$b->eventDate === null, $b->eventDate, $b->title]);
        return $upcoming;
    }
}
