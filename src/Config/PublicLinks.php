<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Public ILIAS addresses for companies and trainers (letters, mails):
 * core registration and login page. Nothing of our own, only core URLs.
 */
final class PublicLinks
{
    /** ILIAS registration page (core register.php); the code is typed in there. */
    public static function registrationUrl(): string
    {
        return self::base() . '/register.php?client_id=' . rawurlencode((string) CLIENT_ID);
    }

    /** ILIAS login page in German, also for users who are already in the public area. */
    public static function loginUrl(): string
    {
        return self::base() . '/login.php?cmd=force_login&lang=de&client_id=' . rawurlencode((string) CLIENT_ID);
    }

    /**
     * Login page with the SchoolAdministration object as target: after the
     * login the user is straight in the object ("Book appointments"); a
     * user who is already logged in goes there directly. '' if the object
     * has no reference outside the trash.
     */
    public static function loginUrlForObject(int $objId): string
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return self::loginUrlForRef((int) $refId);
            }
        }
        return '';
    }

    public static function loginUrlForRef(int $refId): string
    {
        return self::base() . '/login.php?' . http_build_query([
            'cmd' => 'force_login',
            'target' => 'xsa_' . $refId,
            'client_id' => (string) CLIENT_ID,
        ]);
    }

    /** Setting of the plugin administration: the ILIAS address printed in letters. */
    public const LETTER_ADDRESS_SETTING = 'letter_address';

    /**
     * Short ILIAS address for printed letters ([LoginAdresse],
     * [Registrierungslink]): the address set in the plugin administration,
     * else the server address of ILIAS; always without "https://" and
     * without a trailing "/", never a long link with parameters.
     */
    public static function letterAddress(): string
    {
        $set = trim((new Settings())->get(self::LETTER_ADDRESS_SETTING));
        return self::shortAddress($set !== '' ? $set : (defined('ILIAS_HTTP_PATH') ? (string) ILIAS_HTTP_PATH : ''));
    }

    /** "https://host/path/?x=1" -> "host/path" (query, fragment and scheme removed). */
    public static function shortAddress(string $address): string
    {
        $address = trim($address);
        $address = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $address);
        $address = (string) preg_replace('/[?#].*$/', '', $address);
        return rtrim($address, '/');
    }

    private static function base(): string
    {
        self::ensureHttpPath();
        return rtrim((string) ILIAS_HTTP_PATH, '/');
    }

    /**
     * Cron and CLI contexts do not define ILIAS_HTTP_PATH (no HTTP), but the
     * core page service (COPage) needs it as soon as a page object is
     * loaded. Then it is defined from ilias.ini ([server] http_path), the
     * same source core uses for the web.
     */
    public static function ensureHttpPath(): void
    {
        if (defined('ILIAS_HTTP_PATH')) {
            return;
        }
        global $DIC;
        define('ILIAS_HTTP_PATH', rtrim((string) $DIC->iliasIni()->readVariable('server', 'http_path'), '/'));
    }

    /** True if ILIAS registration accepts codes (Administration > Users > Registration). */
    public static function registrationWithCodes(): bool
    {
        $settings = new \ilRegistrationSettings();
        return $settings->getRegistrationType() !== \ilRegistrationSettings::IL_REG_DISABLED
            && ($settings->registrationCodeRequired() || $settings->getAllowCodes());
    }
}
