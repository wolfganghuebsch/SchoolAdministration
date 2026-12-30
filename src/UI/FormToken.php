<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * Every form that changes something has to carry the token of ilCtrl (CSRF).
 * Our own forms are always sent to getFormAction(), which adds it.
 */
final class FormToken
{
    /**
     * Refuses a form without the token of ilCtrl: message, then $fallback.
     * For the GUI that runs the command itself, not for one that forwards it.
     */
    public static function check(object $gui, string $fallback, \ilPlugin $plugin): void
    {
        global $DIC;
        $request = $DIC->http()->request();
        if (self::isFine($request->getMethod(), $request->getQueryParams(), self::given($request->getQueryParams()))) {
            return;
        }
        $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $plugin->txt('cfg_link_invalid'), true);
        $DIC->ctrl()->redirect($gui, $fallback);
    }

    /** @param array<string, mixed> $query */
    public static function isFine(string $method, array $query, bool $tokenGiven): bool
    {
        // cmd=post without the token never gets this far (ilCtrl)
        return strtoupper($method) !== 'POST' || ($query['cmd'] ?? '') === 'post' || $tokenGiven;
    }

    /** @param array<string, mixed> $query */
    private static function given(array $query): bool
    {
        $token = $query[\ilCtrlInterface::PARAM_CSRF_TOKEN] ?? null;
        return is_string($token) && $token !== '' && (new \ilCtrlTokenRepository())->getToken()->verifyWith($token);
    }
}
