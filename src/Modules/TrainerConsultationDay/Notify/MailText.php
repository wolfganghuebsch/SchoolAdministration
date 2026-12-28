<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Letters\XmlTemplate;

/**
 * Fills the editable booking mail texts: [Datum], [Uhrzeit], [Team],
 * [Lehrkräfte], [Raum], [Link], [Betrieb], [Antwortadresse], [Termine].
 * A placeholder without a value stays empty, a line with nothing else is
 * dropped (user decision 2026-12-27: never a name in brackets).
 */
final class MailText
{
    /** @param array<string, string> $values placeholder name (without brackets) => text */
    public static function fill(string $template, array $values): string
    {
        return self::replaceFields($template, static fn(string $name): string => (string) ($values[$name] ?? ''));
    }

    /**
     * Replaces every [field]; a line that only held empty fields is dropped.
     *
     * @param callable(string): string $value value of a field, '' if there is none
     */
    public static function replaceFields(string $text, callable $value): string
    {
        $out = '';
        foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
            $fields = 0;
            $filled = (string) preg_replace_callback('/\[([^\[\]\r\n]{1,80})\]/u', static function (array $m) use ($value, &$fields): string {
                if (!XmlTemplate::isFieldName($m[1])) {
                    return $m[0];
                }
                $fields++;
                return $value(trim($m[1]));
            }, $line);
            if ($fields === 0 || trim($filled) !== '') {
                $out .= $filled;
            }
        }
        return $out;
    }

    /** "13:30–14:00 · Team 1 · Raum 104 (Frau A, Herr B)" – one line of the reminder. */
    public static function appointmentLine(string $time, string $team, string $room, string $teachers): string
    {
        $line = implode(' · ', array_filter([$time, trim($team), trim($room)], 'strlen'));
        return trim($teachers) !== '' ? $line . ' (' . trim($teachers) . ')' : $line;
    }

    /** Default texts are language variables; "\n" in them stands for a line break. */
    public static function lineBreaks(string $text): string
    {
        return str_replace('\n', "\n", $text);
    }
}
