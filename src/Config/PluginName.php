<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * The visible name of the plugin (user decisions 2026-12-26 and 2026-12-27):
 * one name per language, changeable in Administration › General › Name.
 * Language files write {NAME}, in headings and lists of the administration
 * {FULL_NAME} ("Schulias – Klassendatenmanager"). A change works at once; no
 * language file has to be loaded again.
 */
final class PluginName
{
    /** Every other language of ILIAS gets the English name, like the English texts. */
    public const DEFAULTS = ['de' => 'Schulias', 'en' => 'Schulias'];
    /** Explains the default name; a name of the school stands alone. */
    public const EXPLANATIONS = ['de' => 'Klassendatenmanager', 'en' => 'Class Data Manager'];
    public const MAX_LENGTH = 40;
    /** The names the personal calendars have now, as JSON (see updateCalendars()). */
    public const CALENDAR_SETTING = 'plugin_name_calendar';

    /** @var array<string, string> */
    private static array $names = [];

    public static function setting(string $lang): string
    {
        return 'plugin_name_' . $lang;
    }

    /** The name in a language, without one in the language of the page. */
    public static function get(?string $lang = null): string
    {
        $lang = self::lang($lang);
        if (!isset(self::$names[$lang])) {
            $name = trim((new Settings())->get(self::setting($lang)));
            self::$names[$lang] = self::isValid($name) ? $name : self::DEFAULTS[$lang];
        }
        return self::$names[$lang];
    }

    /** The name with its explanation, "Schulias – Klassendatenmanager". */
    public static function full(?string $lang = null): string
    {
        $lang = self::lang($lang);
        return self::explain(self::get($lang), $lang);
    }

    public static function explain(string $name, string $lang): string
    {
        return $name === self::DEFAULTS[$lang] ? $name . ' – ' . self::EXPLANATIONS[$lang] : $name;
    }

    public static function fill(string $text): string
    {
        // most texts have no placeholder: no setting is read for them
        return str_contains($text, 'NAME}') ? strtr($text, ['{NAME}' => self::get(), '{FULL_NAME}' => self::full()]) : $text;
    }

    private static function lang(?string $lang): string
    {
        global $DIC;
        $lang ??= $DIC->language()->getLangKey();
        return isset(self::DEFAULTS[$lang]) ? $lang : 'en';
    }

    /**
     * Letters, digits, spaces and a few signs. No HTML, no "%" (texts go
     * through sprintf) and no braces (ILIAS templates remove them).
     */
    public static function isValid(string $name): bool
    {
        return mb_strlen($name) <= self::MAX_LENGTH && preg_match('/^[\p{L}\p{M}\p{N}][\p{L}\p{M}\p{N} .,:!*+()\/_–-]*$/u', $name) === 1;
    }

    /**
     * Empty = the default. The names are checked before (isValid()).
     *
     * @param array<string, string> $names language => name
     */
    public static function save(Settings $settings, \ilDBInterface $db, array $names): void
    {
        foreach (array_keys(self::DEFAULTS) as $lang) {
            $settings->set(self::setting($lang), $names[$lang] ?? '');
        }
        self::$names = [];
        self::updateCalendars($settings, $db);
    }

    /**
     * The personal calendars the plugin made get the new name, in the
     * language of their owner; a calendar its owner renamed keeps that name.
     * Also called by the cron job, for a name that came with "Einstellungen
     * sichern".
     */
    public static function updateCalendars(Settings $settings, \ilDBInterface $db): void
    {
        global $DIC;
        $old = json_decode($settings->get(self::CALENDAR_SETTING), true);
        $old = is_array($old) ? $old : self::DEFAULTS;
        $new = ['de' => self::get('de'), 'en' => self::get('en')];
        if ($old === $new) {
            return;
        }
        foreach ($new as $lang => $name) {
            $db->manipulateF(
                'UPDATE cal_categories SET title = %s WHERE ' . $db->in('title', array_values($old), false, 'text')
                . ' AND cat_id IN (SELECT c.cat_id FROM xsa_cal_cat c'
                . ' LEFT JOIN usr_pref p ON p.usr_id = c.usr_id AND p.keyword = %s'
                . ' WHERE COALESCE(p.value, %s) ' . ($lang === 'de' ? '=' : '<>') . ' %s)',
                ['text', 'text', 'text', 'text'],
                [$name, 'language', $DIC->language()->getDefaultLanguage(), 'de']
            );
        }
        $settings->set(self::CALENDAR_SETTING, (string) json_encode($new));
    }
}
