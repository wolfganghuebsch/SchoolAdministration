<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Text from outside (uploaded lists, files, names, titles) for places that
 * ILIAS prints as HTML without escaping: titles, labels, infos and options
 * of forms, headings of panels, messages, confirmations. A name in an
 * uploaded list must never become code in the page of a teacher.
 */
final class Html
{
    /** Also escapes braces: the ILIAS templates swallow {word}. */
    public static function e(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * Options of a select field: the texts escaped, the keys kept.
     *
     * @template K of array-key
     * @param array<K, string> $options
     * @return array<K, string>
     */
    public static function options(array $options): array
    {
        return array_map(self::e(...), $options);
    }

    /**
     * Value of an option of a UI select: ILIAS prints it unescaped too, but
     * compares it with what the browser sends, so it cannot be escaped.
     */
    public static function key(string $value): string
    {
        return preg_match('/[&<>"\'{}]/', $value) === 1 ? 'x' . md5($value) : $value;
    }

    /**
     * What a key() stands for.
     *
     * @param iterable<string> $values
     */
    public static function unkey(string $key, iterable $values): string
    {
        foreach ($values as $value) {
            if (self::key((string) $value) === $key) {
                return (string) $value;
            }
        }
        return $key;
    }
}
