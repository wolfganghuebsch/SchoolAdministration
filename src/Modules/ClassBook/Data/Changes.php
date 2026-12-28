<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The history to read: the same change in several hours (excusing a whole
 * day) is one line with all its hours.
 */
final class Changes
{
    /**
     * @param list<array{block: string, student: int, field: string, old: string, new: string, time: int, user: int}> $changes newest first
     * @return list<array{blocks: list<string>, student: int, field: string, old: string, new: string, time: int, user: int}>
     */
    public static function together(array $changes): array
    {
        $list = [];
        foreach ($changes as $c) {
            $key = json_encode([$c['student'], $c['field'], $c['old'], $c['new'], $c['user'], intdiv($c['time'], 60)]);
            $list[$key] ??= ['blocks' => []] + $c;
            $list[$key]['blocks'][] = $c['block'];
        }
        return array_values(array_map(static function (array $c): array {
            unset($c['block']);
            usort($c['blocks'], static fn(string $a, string $b): int => (int) $a <=> (int) $b);
            return $c;
        }, $list));
    }
}
