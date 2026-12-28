<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/**
 * Plain text summary of one procedure for the clipboard: a heading, the
 * state and every step in order of its date, with its details below.
 * Texts and labels come from the caller (language variables).
 */
final class CaseSummary
{
    private const INDENT = '   ';

    /**
     * @param list<array{date: string, label: string, state: string, details: array<string, string>}> $steps
     *        date "Y-m-d" or "Y-m-d H:i" (for the order), details label => value (empty values are left out)
     */
    public static function text(string $heading, string $state, array $steps): string
    {
        usort($steps, static fn(array $a, array $b): int => $a['date'] <=> $b['date']);
        $lines = [$heading, $state];
        foreach ($steps as $i => $step) {
            $lines[] = '';
            $lines[] = ($i + 1) . '. ' . $step['label'] . ' – ' . $step['state'];
            foreach ($step['details'] as $label => $value) {
                $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
                if ($value === '') {
                    continue;
                }
                // a note with several lines stays readable: later lines indented
                $lines[] = self::INDENT . $label . ': ' . str_replace("\n", "\n" . self::INDENT . '  ', $value);
            }
        }
        return implode("\n", $lines) . "\n";
    }
}
