<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/**
 * Where a message comes from: the page as "Sprechtag › 1. Termin" (names of
 * the module and its tabs, never a title of an object, entry or class) and
 * the way back. Both travel in the link of the button, so they are checked
 * again when they come back.
 */
final class PageContext
{
    public const PARAM_PAGE = 'xsa_fb_page';
    public const PARAM_BACK = 'xsa_fb_back';
    public const PARAM_AREA = 'xsa_fb_area';
    private const MAX_PAGE = 200;
    private const MAX_BACK = 1500;

    /** @param list<string> $parts names of the module, tab and sub tab */
    public static function label(array $parts): string
    {
        $clean = [];
        foreach ($parts as $part) {
            // tabs of finished steps begin with a tick
            $part = trim((string) preg_replace('/^[✓\s]+/u', '', strip_tags($part)));
            if ($part !== '' && $part !== end($clean)) {
                $clean[] = $part;
            }
        }
        return self::page(implode(' › ', $clean));
    }

    /** One line of plain text, not too long. */
    public static function page(string $page): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $page)), 0, self::MAX_PAGE);
    }

    /**
     * The page to go back to: only a page of this ILIAS that shows something.
     * '' for everything else (another host, a posted form, a link that
     * changes data and therefore carries the token of ilCtrl).
     */
    public static function back(string $url): string
    {
        if (strlen($url) > self::MAX_BACK || !preg_match('~^ilias\.php\?[A-Za-z0-9_\-.,=&%\[\]:+]+$~D', $url)) {
            return '';
        }
        parse_str(substr($url, strlen('ilias.php?')), $query);
        return isset($query['token']) || isset($query['rtoken']) || ($query['cmd'] ?? '') === 'post' ? '' : $url;
    }

    /** back() of the request, '' if it was a posted form. */
    public static function backOf(string $method, string $path, string $query): string
    {
        return strtoupper($method) === 'GET' ? self::back(basename($path) . '?' . $query) : '';
    }
}
