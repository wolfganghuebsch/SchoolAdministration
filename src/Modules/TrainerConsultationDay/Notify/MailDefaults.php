<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;

/**
 * Default texts of the mails of a day. The invitation has a default of the
 * administration (Modules › consultation day › Mails), else the text of the
 * language (a day for parents: its own, Audience); the reminder says "by letter" or "by e-mail" as the day invites.
 */
final class MailDefaults
{
    public const INVITE_SUBJECT = 'tcd_invite_subject';
    public const INVITE_BODY = 'tcd_invite_body';

    public static function key(string $mail, string $part, string $inviteBy): string
    {
        $suffix = $mail === DaySettings::INVITATION && $part === 'body' && $inviteBy === DaySettings::BY_MAIL ? '_by_mail' : '';
        return 'tcd_mail_default_' . $mail . '_' . $part . $suffix;
    }

    /** @param 'subject'|'body' $part */
    public static function text(\ilPlugin $plugin, string $mail, string $part, string $inviteBy): string
    {
        if ($mail === DaySettings::INVITE) {
            $saved = trim((new Settings())->get(Audience::setting($part === 'subject' ? self::INVITE_SUBJECT : self::INVITE_BODY)));
            if ($saved !== '') {
                return $saved;
            }
        }
        return MailText::lineBreaks($plugin->txt(self::key($mail, $part, $inviteBy)));
    }

    /** What is stored: null while the text is the default, so the default of the other way stays possible. */
    public static function changed(\ilPlugin $plugin, string $mail, string $part, string $inviteBy, string $text): ?string
    {
        $text = str_replace("\r\n", "\n", $text);
        return trim($text) === trim(self::text($plugin, $mail, $part, $inviteBy)) ? null : $text;
    }
}
