<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

/**
 * HTML of the tab "Übersicht" that the ILIAS UI framework does not offer
 * (user decision 2026-12-26): rows one can tap as a whole, calendar
 * leaves, people and numbers. Styles: templates/css/overview.css. Takes
 * plain text and escapes it; only $icon and $contact are HTML.
 */
final class OverviewRows
{
    /** due within this number of days (or already over): highlighted */
    public const SOON_DAYS = 7;

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param string $date Y-m-d or '' */
    public static function isSoon(string $date, string $today): bool
    {
        return $date !== '' && $date <= date('Y-m-d', (int) strtotime($today . ' +' . self::SOON_DAYS . ' days'));
    }

    /** @param list<string> $rows */
    public static function list(array $rows): string
    {
        return '<ul class="xsa-ov-list">' . implode('', array_map(static fn(string $r): string => '<li>' . $r . '</li>', $rows)) . '</ul>';
    }

    /** "Jetzt zu tun": icon, title, what is open, until when. */
    public static function todo(string $icon, string $title, string $detail, string $due, bool $soon, string $link): string
    {
        return self::row(
            '<span class="xsa-ov-icon">' . $icon . '</span>',
            $title,
            $detail,
            $due === '' ? '' : '<span class="xsa-ov-due' . ($soon ? ' xsa-ov-soon' : '') . '">' . self::e($due) . '</span>',
            $link
        );
    }

    /** "Nächste Termine": a calendar leaf; the whole date is in $detail. */
    public static function date(string $month, string $day, string $title, string $detail, string $link): string
    {
        return self::row(
            '<span class="xsa-ov-leaf" aria-hidden="true"><small>' . self::e($month) . '</small><b>' . self::e($day) . '</b></span>',
            $title,
            $detail,
            '',
            $link
        );
    }

    private static function row(string $before, string $title, string $detail, string $after, string $link): string
    {
        $html = $before
            . '<span class="xsa-ov-text"><b>' . self::e($title) . '</b>' . ($detail !== '' ? '<span>' . self::e($detail) . '</span>' : '') . '</span>'
            . $after;
        return $link !== ''
            ? '<a class="xsa-ov-row" href="' . self::e($link) . '">' . $html . '<span class="xsa-ov-go" aria-hidden="true">›</span></a>'
            : '<div class="xsa-ov-row">' . $html . '</div>';
    }

    public static function nothing(string $text, bool $done): string
    {
        return '<p class="xsa-ov-none">' . ($done ? '<span class="xsa-ov-ok" aria-hidden="true">✓</span>' : '') . self::e($text) . '</p>';
    }

    /** One class office; $name '' = nobody yet. */
    public static function person(string $office, string $name, string $nobody, string $contact): string
    {
        return '<li><small>' . self::e($office) . '</small>'
            . ($name !== '' ? '<b>' . self::e($name) . '</b>' : '<span class="xsa-ov-nobody">' . self::e($nobody) . '</span>')
            . $contact . '</li>';
    }

    /** One number as a link to call; text that is no single number stays text. */
    public static function phone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            return '';
        }
        $number = (string) preg_replace('/[^\d+]/', '', str_replace('(0)', '', $phone));
        return preg_match('/^\+?[\d\s().\/-]+$/', $phone) === 1 && preg_match('/^\+?\d{5,15}$/', $number) === 1
            ? '<a href="tel:' . $number . '">' . self::e($phone) . '</a>'
            : '<span>' . self::e($phone) . '</span>';
    }

    /** "%d Schüler*innen" with the number large above the word. */
    public static function number(string $text, int $count): string
    {
        return '<li>' . str_replace('%d', '<b>' . $count . '</b>', self::e($text)) . '</li>';
    }
}
