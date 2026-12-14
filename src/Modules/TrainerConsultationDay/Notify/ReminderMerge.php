<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\Trainee;

/**
 * Fills the reminder mail with the values of a letter: the same field names
 * as in the letter template ([AnredeBrief] or [Anrede-Brief], [Benutzername],
 * data columns, …). The text between [AZUBIS_ANFANG] and [AZUBIS_ENDE] is
 * repeated for every trainee of the letter. Trainee name, class and company
 * are also known by their usual names when no column is mapped to them.
 * Unknown fields stay as they are.
 */
final class ReminderMerge
{
    public const BLOCK_START = 'AZUBIS_ANFANG';
    public const BLOCK_END = 'AZUBIS_ENDE';
    /** Names of trainee fields that work without a column mapping. */
    public const TRAINEE_NAMES = [
        'Schüler-Vorname' => F::TRAINEE_FIRST_NAME,
        'Schüler-Nachname' => F::TRAINEE_LAST_NAME,
        'Klasse' => F::TRAINEE_CLASS,
    ];
    public const COMPANY_NAME = 'Betrieb';

    /** @return list<string> field names used in the text (without the block markers) */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\[([^\[\]\r\n]{1,80})\]/u', $text, $m);
        $names = array_values(array_unique(array_map('trim', $m[1])));
        return array_values(array_filter($names, static fn(string $n) => $n !== '' && !in_array($n, [self::BLOCK_START, self::BLOCK_END], true)));
    }

    /**
     * @param array<string, string> $overrides field name => value, before everything else (e.g. [Startpasswort])
     */
    public static function fill(string $text, Letter $letter, Recipient $recipient, array $overrides = []): string
    {
        $over = [];
        foreach ($overrides as $name => $value) {
            $over[Placeholders::loose($name)] = $value;
        }
        $top = static function (string $name) use ($letter, $recipient, $over): ?string {
            $loose = Placeholders::loose($name);
            if (isset($over[$loose])) {
                return $over[$loose];
            }
            $value = $letter->lookup($name);
            if ($value !== null) {
                return str_replace(Placeholders::LINE_BREAK, "\n", $value);
            }
            if ($loose === Placeholders::loose(self::COMPANY_NAME)) {
                return trim($recipient->get(F::COMPANY->value));
            }
            return null;
        };
        // the trainee block, once per trainee
        $pattern = '/\[' . self::BLOCK_START . '\](.*?)\[' . self::BLOCK_END . '\]\R?/su';
        $items = $letter->itemLookups();
        $trainees = $recipient->getTrainees();
        $text = (string) preg_replace_callback($pattern, static function (array $m) use ($items, $trainees, $top): string {
            $out = '';
            foreach ($trainees as $i => $trainee) {
                $item = $items[$i] ?? null;
                $out .= self::replace($m[1], static fn(string $name) => ($item !== null ? $item($name) : null)
                    ?? self::traineeValue($trainee, $name)
                    ?? $top($name));
            }
            return $out;
        }, $text);
        return self::replace($text, $top);
    }

    /** @param callable(string): ?string $lookup */
    private static function replace(string $text, callable $lookup): string
    {
        return (string) preg_replace_callback('/\[([^\[\]\r\n]{1,80})\]/u', static function (array $m) use ($lookup): string {
            $value = $lookup(trim($m[1]));
            return $value ?? $m[0];
        }, $text);
    }

    private static function traineeValue(Trainee $trainee, string $name): ?string
    {
        foreach (self::TRAINEE_NAMES as $known => $field) {
            if (Placeholders::loose($known) === Placeholders::loose($name)) {
                return trim($trainee->get($field->value));
            }
        }
        return null;
    }
}
