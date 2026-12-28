<?php

declare(strict_types=1);

namespace SchoolAdministration\Demo;

/**
 * An object filled with demo data (Einstellungen › Demodaten, user decision
 * 2026-12-18): it sends no mails, creates no ILIAS accounts and writes no
 * calendar entries. Every place that would do so asks here first.
 */
final class Demo
{
    /** @var array<int, bool> obj id => demo */
    private static array $cache = [];

    public static function isDemo(int $objId): bool
    {
        if ($objId <= 0) {
            return false;
        }
        if (!isset(self::$cache[$objId])) {
            global $DIC;
            $db = $DIC->database();
            $set = $db->queryF('SELECT is_demo FROM xsa_data WHERE id = %s', ['integer'], [$objId]);
            $row = $db->fetchAssoc($set);
            self::$cache[$objId] = $row !== null && (int) ($row['is_demo'] ?? 0) === 1;
        }
        return self::$cache[$objId];
    }

    /** True if the entry belongs to a demo object. */
    public static function isDemoEntry(int $entryId): bool
    {
        global $DIC;
        return $entryId > 0 && self::isDemo((new \SchoolAdministration\Hub\EntryRepository($DIC->database()))->objIdOf($entryId));
    }

    public static function set(\ilDBInterface $db, int $objId, bool $demo): void
    {
        $db->update('xsa_data', ['is_demo' => ['integer', $demo ? 1 : 0]], ['id' => ['integer', $objId]]);
        self::$cache[$objId] = $demo;
    }
}
