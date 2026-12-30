<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Hub\LearningPages;

/**
 * To-dos on the exercises of learning module pages. They belong to another
 * plugin (LearningPageAssistant), which makes, keeps, reminds of and changes
 * them; here they are only shown, so that everything stands under "To-dos"
 * (user message 2026-12-29, "man muss alles an einer stelle bearbeiten
 * können"). Without that plugin, or with one that lacks a method or fails,
 * there simply are none. What it returns is never trusted: other people's rows
 * and addresses outside this ILIAS are dropped.
 *
 * @phpstan-type Given array{title: string, url: string, edit: string, due: string, group: int, done: int, total: int, closed: bool}
 */
final class PageTodos
{
    /** Parameter with the way back, added to the addresses of their windows */
    public const BACK = 'back_url';
    private const SESSION = 'xsa_todo_pages';
    /** The number in the main bar stands on every page: asked again after so many seconds. */
    private const KEEP = 60;

    /** @return list<array<string, mixed>> rows of OwnTodos, kind "page"; kept for a minute, see forget() */
    public static function ofUser(int $userId): array
    {
        $kept = \ilSession::get(self::SESSION);
        if (is_array($kept) && ($kept['user'] ?? 0) === $userId && self::isFresh((int) ($kept['time'] ?? 0), time())) {
            return (array) ($kept['items'] ?? []);
        }
        $items = self::own(LearningPages::call('getOpenTodos', [[$userId]]), $userId, time());
        \ilSession::set(self::SESSION, ['user' => $userId, 'time' => time(), 'items' => $items]);
        return $items;
    }

    public static function isFresh(int $time, int $now): bool
    {
        return $time > $now - self::KEEP && $time <= $now;
    }

    /** The page "To-dos" itself always shows the current state. */
    public static function forget(): void
    {
        \ilSession::clear(self::SESSION);
    }

    /** @return list<Given> */
    public static function givenBy(int $teacherId, string $back): array
    {
        $list = [];
        foreach (self::rows(LearningPages::call('getGivenTodos', [$teacherId, $back])) as $row) {
            $total = max(0, self::int($row['total'] ?? 0));
            $list[] = [
                'title' => self::text($row['title'] ?? ''),
                'url' => self::url($row['url'] ?? ''),
                'edit' => self::withBack(self::url($row['edit_url'] ?? ''), $back),
                'due' => self::due($row['due'] ?? null),
                'group' => self::int($row['group_ref_id'] ?? 0),
                'done' => min($total, max(0, self::int($row['done'] ?? 0))),
                'total' => $total,
                'closed' => (bool) ($row['closed'] ?? false),
            ];
        }
        return $list;
    }

    /** @return array<int, string> groups that have this page as a to-do now: ref id => due ("": none) */
    public static function groupsWith(int $refId, int $pageId): array
    {
        $list = [];
        foreach (self::rows(LearningPages::call('getTodosForPage', [$refId, $pageId])) as $row) {
            $group = self::int($row['group_ref_id'] ?? 0);
            if ($group > 0 && !($row['closed'] ?? false)) {
                $list[$group] = self::due($row['due'] ?? null);
            }
        }
        return $list;
    }

    /** Their window to give this page with its exercises, "": not possible. */
    public static function assignUrl(int $refId, int $pageId, string $back): string
    {
        return self::withBack(self::url(LearningPages::call('getAssignUrl', [$refId, $pageId, $back])), $back);
    }

    /** @return list<array<string, mixed>> */
    public static function own(mixed $rows, int $userId, int $now): array
    {
        $items = [];
        $today = date('Y-m-d', $now);
        $from = date('Y-m-d', $now - OwnTodos::DAYS * 86400);
        foreach (self::rows($rows) as $row) {
            $due = self::due($row['due'] ?? null);
            $done = !($row['open'] ?? true);
            // over for long, or done without a day that says for how long to show it
            if (self::int($row['user_id'] ?? 0) !== $userId || $due !== '' && $due < $from || $done && $due === '') {
                continue;
            }
            $group = self::int($row['group_ref_id'] ?? 0);
            $items[] = [
                'kind' => 'page',
                'id' => self::text($row['id'] ?? ''),
                'title' => self::text($row['title'] ?? ''),
                'due' => $due,
                'from' => $group > 0 ? (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($group)) : '',
                'by' => 'page',
                'ref' => 0,
                'sub' => 0,
                'exc' => 0,
                'done' => $done,
                'late' => !$done && $due !== '' && $due < $today,
                'tick' => false,
                'sheet' => false,
                'missing' => [],
                'url' => self::url($row['url'] ?? ''),
            ];
        }
        return $items;
    }

    /** A day, however it is written: "2027-01-10", with a time, or a time stamp. */
    public static function due(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value) || is_string($value) && ctype_digit($value)) {
            return (int) $value > 0 ? date('Y-m-d', (int) $value) : '';
        }
        return is_string($value) && preg_match('/^([1-9]\d{3}-\d\d-\d\d)(?:[ T]|$)/', $value, $m) === 1 && strtotime($m[1]) !== false ? $m[1] : '';
    }

    /** Only pages of this ILIAS, else "". Permanent links are "goto.php/…", or "go/…" with the support for search engines of ILIAS. */
    public static function url(mixed $value): string
    {
        if (!is_string($value) || preg_match('/[\x00-\x20\\\\]/', $value) === 1) {
            return '';
        }
        $path = $value;
        if (defined('ILIAS_HTTP_PATH') && str_starts_with($value, ILIAS_HTTP_PATH . '/')) {
            $path = substr($value, strlen(ILIAS_HTTP_PATH) + 1);
        }
        return preg_match('~^(?:\./)?(?:ilias\.php\?|goto\.php[/?]|go/)~', $path) === 1 ? $value : '';
    }

    /** Adds the way back, unless the address has one already. */
    public static function withBack(string $url, string $back): string
    {
        if ($url === '') {
            return '';
        }
        if (preg_match('/[?&]' . self::BACK . '=/', $url) === 1) {
            return $url;
        }
        [$page, $anchor] = explode('#', $url, 2) + [1 => ''];
        return $page . (str_contains($page, '?') ? '&' : '?') . self::BACK . '=' . rawurlencode($back) . ($anchor !== '' ? '#' . $anchor : '');
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    private static function int(mixed $value): int
    {
        return is_scalar($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
