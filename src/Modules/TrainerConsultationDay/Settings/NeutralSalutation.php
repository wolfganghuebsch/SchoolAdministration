<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

use SchoolAdministration\Config\Settings;

/**
 * The neutral salutation of letters and the reminder mail ("Liebe
 * Ausbilderin, lieber Ausbilder"): set in the administration (Modules ›
 * trainer consultation day › Defaults), a consultation day can overwrite it
 * (mail settings of the object). A day for parents has its own (Audience).
 */
final class NeutralSalutation
{
    public const SETTING = 'tcd_neutral_salutation';

    /** The text of the day, else of the administration, else the default of the language. */
    public static function resolve(string $day, string $administration, string $default): string
    {
        foreach ([$day, $administration, $default] as $text) {
            if (trim($text) !== '') {
                return trim($text);
            }
        }
        return '';
    }

    public static function forDay(DaySettings $s, \ilPlugin $plugin): string
    {
        return self::resolve($s->salutation, self::administration(), $plugin->txt('tcd_neutral_salutation_default'));
    }

    public static function administration(): string
    {
        return trim((new Settings())->get(Audience::setting(self::SETTING)));
    }
}
