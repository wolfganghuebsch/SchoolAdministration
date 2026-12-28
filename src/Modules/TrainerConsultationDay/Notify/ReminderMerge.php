<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Letters\XmlTemplate;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\Trainee;

/**
 * Fills the reminder mail with the values of a letter: the same field names
 * as in the letter template ([AnredeBrief] or [Anrede-Brief], [Benutzername],
 * data columns, …). The text between [AZUBIS_ANFANG] and [AZUBIS_ENDE] is
 * repeated for every trainee of the letter. Trainee name, class and company
 * are also known by their usual names when no column is mapped to them.
 * A field without a value stays empty, a line with nothing else is dropped.
 */
final class ReminderMerge
{
    public const BLOCK_START = 'AZUBIS_ANFANG';
    public const BLOCK_END = 'AZUBIS_ENDE';
    private const BLOCK = '/\[' . self::BLOCK_START . '\](.*?)\[' . self::BLOCK_END . '\]\R?/su';
    /** "[" of a value: it is no field. */
    private const BRACKET = "\u{E011}";
    /** Names of trainee fields that work without a column mapping. */
    public const TRAINEE_NAMES = [
        'Schüler-Vorname' => F::TRAINEE_FIRST_NAME,
        'Schüler-Nachname' => F::TRAINEE_LAST_NAME,
        'Klasse' => F::TRAINEE_CLASS,
    ];
    public const COMPANY_NAME = 'Betrieb';
    /** The same on a day for parents: their names. */
    public const PARENTS_NAME = 'Eltern';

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
            if (in_array($loose, [Placeholders::loose(self::COMPANY_NAME), Placeholders::loose(self::PARENTS_NAME)], true)) {
                return trim($recipient->get(F::COMPANY->value));
            }
            return null;
        };
        // the trainee block, once per trainee
        $items = $letter->itemLookups();
        $trainees = $recipient->getTrainees();
        $text = (string) preg_replace_callback(self::BLOCK, static function (array $m) use ($items, $trainees, $top): string {
            $out = '';
            foreach ($trainees as $i => $trainee) {
                $item = $items[$i] ?? null;
                $out .= self::replace($m[1], static fn(string $name) => ($item !== null ? $item($name) : null)
                    ?? self::traineeValue($trainee, $name)
                    ?? $top($name));
            }
            return $out;
        }, $text);
        return str_replace(self::BRACKET, '[', self::replace($text, $top));
    }

    /**
     * Fields of the text that stay empty in this mail.
     *
     * @param array<string, string> $overrides see fill()
     * @return list<string>
     */
    public static function emptyFields(string $text, Letter $letter, Recipient $recipient, array $overrides = []): array
    {
        preg_match_all(self::BLOCK, $text, $m);
        $empty = [];
        foreach (self::placeholders((string) preg_replace(self::BLOCK, '', $text)) as $name) {
            if (XmlTemplate::isFieldName($name) && trim(self::fill('[' . $name . ']', $letter, $recipient, $overrides)) === '') {
                $empty[] = $name;
            }
        }
        foreach (self::placeholders(implode("\n", $m[1])) as $name) {
            $all = self::fill('[' . self::BLOCK_START . '][' . $name . ']|[' . self::BLOCK_END . ']', $letter, $recipient, $overrides);
            if (XmlTemplate::isFieldName($name) && in_array('', array_map('trim', array_slice(explode('|', $all), 0, -1)), true)) {
                $empty[] = $name;
            }
        }
        return array_values(array_unique($empty));
    }

    /** @param callable(string): ?string $lookup */
    private static function replace(string $text, callable $lookup): string
    {
        return MailText::replaceFields($text, static function (string $name) use ($lookup): string {
            return str_replace('[', self::BRACKET, (string) $lookup($name));
        });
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
