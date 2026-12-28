<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Names the fields that stay empty and for whom, before letters are printed
 * or mails are sent: "Straße (Muster GmbH), Ort (Muster GmbH; Test AG und
 * 3 weitere), Schule (bei allen)". A letter itself never shows a gap.
 */
final class EmptyHint
{
    private const NAMES = 2;

    /**
     * @param array<string, list<string>> $fields field => recipients without a value
     * @param int $total number of all recipients
     * @param callable(string): string $txt
     */
    public static function text(array $fields, int $total, callable $txt): string
    {
        $parts = [];
        foreach ($fields as $field => $names) {
            if ($names === []) {
                continue;
            }
            $shown = implode('; ', array_slice($names, 0, self::NAMES));
            $more = count($names) - self::NAMES;
            $parts[] = $field . ' (' . match (true) {
                count($names) >= $total && $total > 1 => $txt('ltr_empty_all'),
                $more > 0 => sprintf($txt('ltr_empty_more'), $shown, $more),
                default => $shown,
            } . ')';
        }
        return implode(', ', $parts);
    }
}
