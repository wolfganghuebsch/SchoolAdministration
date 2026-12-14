<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

/**
 * Fills the editable booking mail texts: [Datum], [Uhrzeit], [Team],
 * [Lehrkräfte], [Raum], [Link], [Betrieb], [Antwortadresse], [Termine].
 * Unknown placeholders stay as they are.
 */
final class MailText
{
    /** @param array<string, string> $values placeholder name (without brackets) => text */
    public static function fill(string $template, array $values): string
    {
        $replace = [];
        foreach ($values as $name => $value) {
            $replace['[' . $name . ']'] = $value;
        }
        return strtr($template, $replace);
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
