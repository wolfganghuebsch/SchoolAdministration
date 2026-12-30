<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/**
 * The page a person is on when she taps "Feedback" (user message
 * 2026-12-29). The pages of the plugin name themselves with set(); every
 * other page of ILIAS is named by its kind only ("Kurs", "Dashboard"),
 * never by its title, which could name a class or a person.
 */
final class PageSource
{
    /** Pages of ILIAS without an object: base class => language variable of ILIAS. */
    private const PAGES = [
        'ildashboardgui' => 'dash_dashboard',
        'ilmailgui' => 'mail',
        'ilsearchcontrollergui' => 'search',
    ];
    /** The same inside the dashboard: class => language variable. */
    private const DASHBOARD = [
        'ilpersonalprofilegui' => 'personal_profile',
        'ilpersonalsettingsgui' => 'personal_settings',
        'ilcontactgui' => 'mail_addressbook',
        'ilpersonalworkspacegui' => 'personal_resources',
        'ilachievementsgui' => 'pd_achievements',
    ];

    /** @var array{0: string, 1: string, 2: ?string}|null */
    private static ?array $set = null;

    /** @param ?string $back null: the page of this request */
    public static function set(string $area, string $page, ?string $back = null): void
    {
        self::$set = [in_array($area, Feedback::AREAS, true) ? $area : Feedback::ILIAS, $page, $back];
    }

    /** @return array<string, string> parameters for the link of the button */
    public static function parameters(): array
    {
        global $DIC;
        $request = $DIC->http()->request();
        [$area, $page, $back] = self::$set ?? [...self::ofIlias($request->getQueryParams()), null];
        return [
            PageContext::PARAM_AREA => $area,
            PageContext::PARAM_PAGE => PageContext::page($page),
            PageContext::PARAM_BACK => $back ?? PageContext::backOf($request->getMethod(), $request->getUri()->getPath(), $request->getUri()->getQuery()),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: string, 1: string} area, page
     */
    private static function ofIlias(array $query): array
    {
        global $DIC;
        $value = static fn(string $key): string => is_string($query[$key] ?? null) ? strtolower($query[$key]) : '';
        if ($value('cname') === strtolower(\ilSchoolAdministrationPlugin::PLUGIN_NAME)) {
            return [Feedback::PLUGIN, $DIC->language()->txt('administration')];
        }
        if (str_starts_with($value('cmdClass'), 'ilschooladministration')) {
            return [Feedback::PLUGIN, ''];
        }
        $key = self::pageKey($value('baseClass'), $value('cmdClass'));
        if ($key !== '') {
            return [Feedback::ILIAS, self::text($key)];
        }
        return [Feedback::ILIAS, self::objectName((int) $value('ref_id'))];
    }

    /** Language variable of a page without an object, '' if there is none. */
    public static function pageKey(string $baseClass, string $cmdClass): string
    {
        $key = self::PAGES[strtolower($baseClass)] ?? '';
        if ($key !== self::PAGES['ildashboardgui']) {
            return $key;
        }
        // the calendar has a class of its own for every view
        return str_starts_with(strtolower($cmdClass), 'ilcalendar') ? 'calendar' : self::DASHBOARD[strtolower($cmdClass)] ?? $key;
    }

    private static function objectName(int $refId): string
    {
        global $DIC;
        $type = $refId > 0 ? (string) \ilObject::_lookupType($refId, true) : '';
        if ($type === '') {
            return '';
        }
        if ($type === 'root') {
            return self::text('repository');
        }
        return $DIC['objDefinition']->isPlugin($type) ? \ilObjectPlugin::lookupTxtById($type, 'obj_' . $type) : self::text('obj_' . $type);
    }

    /** '' for a variable ILIAS does not know. */
    private static function text(string $key): string
    {
        global $DIC;
        $text = $DIC->language()->txt($key);
        return $text === '-' . $key . '-' ? '' : $text;
    }
}
