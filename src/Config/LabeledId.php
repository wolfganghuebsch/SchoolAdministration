<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Tag inputs work with strings. Objects are shown as "Title [id]" so that
 * titles may repeat; the id is read back from the brackets.
 */
final class LabeledId
{
    public static function encode(string $title, int $id): string
    {
        return trim($title) . ' [' . $id . ']';
    }

    /**
     * @param mixed $labels value of a tag input
     * @return list<int>
     */
    public static function decode(mixed $labels): array
    {
        if (!is_array($labels)) {
            return [];
        }
        $ids = [];
        foreach ($labels as $label) {
            if (is_string($label) && preg_match('/\[(\d+)\]\s*$/', $label, $m)) {
                $ids[] = (int) $m[1];
            }
        }
        return array_values(array_unique($ids));
    }
}
