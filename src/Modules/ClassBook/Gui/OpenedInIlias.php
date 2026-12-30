<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

/**
 * What this person opened in ILIAS last (user message 2026-12-28), newest
 * first. ILIAS remembers it itself: objects and wiki pages in the navigation
 * history ("Zuletzt besucht"), which holds only about ten entries, groups and
 * categories included; everything older in read_event, the pages of a
 * learning module in lm_read_event. Who switched the history off in the ILIAS
 * settings is offered nothing, from none of them. The plugin only reads.
 */
final class OpenedInIlias
{
    /** Pages of one learning module, else they fill the whole list */
    private const PAGES = 3;
    private const DAYS = 30;
    /** Objects read before the ones in the history */
    private const EARLIER = 30;
    /** Values of the ILIAS setting "Zuletzt besucht" (preference store_last_visited) */
    private const ONLY_SESSION = 1;
    private const NEVER = 2;

    /** ILIAS is not to remember what this person opens. */
    public static function isOff(): bool
    {
        return self::setting() === self::NEVER;
    }

    private static function setting(): int
    {
        global $DIC;
        return (int) ($DIC->user()->prefs['store_last_visited'] ?? 0);
    }

    /**
     * @param list<string> $types object types to look for
     * @return list<array{ref: int, sub: int}> sub: page of a learning module or wiki, 0: the object itself
     */
    public static function of(int $userId, array $types): array
    {
        global $DIC;
        if (self::isOff()) {
            return [];
        }
        $items = array_values(array_filter($DIC['ilNavigationHistory']->getItems(), static fn(array $i): bool => in_array($i['type'] ?? '', $types, true)));
        if (self::setting() !== self::ONLY_SESSION) {
            $items = self::withEarlier($items, self::earlier($DIC->database(), $userId, $types));
        }
        $pages = [];
        foreach ($items as $item) {
            if (($item['type'] ?? '') === 'lm') {
                $pages[(int) $item['ref_id']] ??= self::pages($DIC->database(), \ilObject::_lookupObjId((int) $item['ref_id']), $userId);
            }
        }
        return self::order($items, $pages);
    }

    /**
     * The pages of a learning module stand in front of the module itself.
     *
     * @param array<array{ref_id?: int|string, type?: string, sub_obj_id?: int|string|null}> $items history of ILIAS, newest first
     * @param array<int, list<int>> $pages ref id of a learning module => its pages, newest first
     * @return list<array{ref: int, sub: int}>
     */
    public static function order(array $items, array $pages): array
    {
        $list = [];
        foreach ($items as $item) {
            $ref = (int) ($item['ref_id'] ?? 0);
            // only of a wiki is the part of an object a page with its own link
            $subs = ($item['type'] ?? '') === 'wiki' ? [(int) ($item['sub_obj_id'] ?? 0)] : [...($pages[$ref] ?? []), 0];
            foreach ($subs as $sub) {
                $list[$ref . ':' . $sub] ??= ['ref' => $ref, 'sub' => $sub];
            }
        }
        return array_values($list);
    }

    /**
     * The history has the last ones, so whatever is not in it is older.
     *
     * @param list<array<string, mixed>> $items
     * @param list<array{ref_id: int, type: string}> $earlier
     * @return list<array<string, mixed>>
     */
    public static function withEarlier(array $items, array $earlier): array
    {
        $known = array_map('intval', array_column($items, 'ref_id'));
        foreach ($earlier as $item) {
            if (!in_array($item['ref_id'], $known, true)) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * @param list<string> $types
     * @return list<array{ref_id: int, type: string}>
     */
    private static function earlier(\ilDBInterface $db, int $userId, array $types): array
    {
        global $DIC;
        $db->setLimit(self::EARLIER);
        $set = $db->query(
            'SELECT e.obj_id, o.type FROM read_event e JOIN object_data o ON o.obj_id = e.obj_id WHERE e.usr_id = ' . $db->quote($userId, 'integer')
            . ' AND e.last_access > ' . $db->quote(time() - self::DAYS * 86400, 'integer') . ' AND ' . $db->in('o.type', $types, false, 'text')
            . ' ORDER BY e.last_access DESC'
        );
        $list = [];
        while ($row = $db->fetchAssoc($set)) {
            // ILIAS notes the object, not the place; the first one she may open
            foreach (\ilObject::_getAllReferences((int) $row['obj_id']) as $refId) {
                if (!\ilObject::_isInTrash((int) $refId) && $DIC->access()->checkAccess('read', '', (int) $refId)) {
                    $list[] = ['ref_id' => (int) $refId, 'type' => (string) $row['type']];
                    break;
                }
            }
        }
        return $list;
    }

    /** @return list<int> */
    private static function pages(\ilDBInterface $db, int $lmId, int $userId): array
    {
        $db->setLimit(self::PAGES);
        $set = $db->queryF(
            "SELECT d.obj_id FROM lm_read_event e JOIN lm_data d ON d.obj_id = e.obj_id WHERE d.lm_id = %s AND d.type = 'pg' AND e.usr_id = %s AND e.last_access > %s ORDER BY e.last_access DESC",
            ['integer', 'integer', 'integer'],
            [$lmId, $userId, time() - self::DAYS * 86400]
        );
        $pages = [];
        while ($row = $db->fetchAssoc($set)) {
            $pages[] = (int) $row['obj_id'];
        }
        return $pages;
    }
}
