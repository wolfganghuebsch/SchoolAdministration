<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Transfer;

/**
 * Recognises incoming rows among the existing ones by their key and says
 * whether each is new, changed or the same (pure, tested).
 */
final class RowMatch
{
    public const NEW = 'new';
    public const CHANGED = 'changed';
    public const SAME = 'same';

    /** @param array<string, mixed> $row */
    public static function key(array $row, array $keyColumns): string
    {
        return json_encode(array_map(static fn(string $c): string => mb_strtolower(trim((string) ($row[$c] ?? ''))), $keyColumns), JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed>|null $existing
     * @param list<string> $ignore columns not compared (ids, owner …)
     */
    public static function status(array $incoming, ?array $existing, array $ignore): string
    {
        if ($existing === null) {
            return self::NEW;
        }
        foreach ($incoming as $column => $value) {
            if (in_array($column, $ignore, true) || !array_key_exists($column, $existing)) {
                continue;
            }
            if ((string) $value !== (string) ($existing[$column] ?? '')) {
                return self::CHANGED;
            }
        }
        return self::SAME;
    }
}
