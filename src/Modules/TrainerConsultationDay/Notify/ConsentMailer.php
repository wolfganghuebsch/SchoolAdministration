<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\School\Staff;

/**
 * Asks the class teachers of another class whether it may take part in a
 * consultation day (user decision 2026-12-26): ILIAS mail from the account
 * of the person who asks, with a link to their own class, where they agree
 * or decline. Text: Administration › Modules › consultation day › Mails.
 */
final class ConsentMailer
{
    public const SUBJECT = 'tcd_consent_subject';
    public const BODY = 'tcd_consent_body';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    /** @param 'subject'|'body' $part */
    public static function text(\ilPlugin $plugin, string $part): string
    {
        $saved = trim((new Settings())->get($part === 'subject' ? self::SUBJECT : self::BODY));
        return $saved !== '' ? $saved : self::defaultText($plugin, $part);
    }

    /** @param 'subject'|'body' $part */
    public static function defaultText(\ilPlugin $plugin, string $part): string
    {
        return MailText::lineBreaks($plugin->txt('tcd_mail_default_consent_' . $part));
    }

    /** @return list<string> logins of the class teachers who can be asked */
    public static function recipients(int $objId): array
    {
        return array_values(array_filter(array_map(
            static fn(int $id): string => (string) \ilObjUser::_lookupLogin($id),
            Staff::classTeachers($objId)
        ), 'strlen'));
    }

    /** False if the mail could not be sent; a demo object sends none and counts as asked. */
    public function send(Entry $entry, int $objId, int $senderId): bool
    {
        if (Demo::isDemo($entry->objId) || Demo::isDemo($objId)) {
            return true;
        }
        $logins = self::recipients($objId);
        if ($logins === []) {
            return false;
        }
        PublicLinks::ensureHttpPath();
        $name = \ilObjUser::_lookupName($senderId);
        $values = [
            'Klasse' => \ilObjSchoolAdministration::lookupClassTitle($objId),
            'Sprechtag' => $entry->title,
            'Sprechtag-Datum' => $entry->eventDate !== null ? date('d.m.Y', (int) strtotime($entry->eventDate)) : '–',
            'Organisiert von' => \ilObjSchoolAdministration::lookupClassTitle($entry->objId),
            'Link' => \ilLink::_getStaticLink(GroupLink::aliveRef($objId), 'xsa', true, 'day' . $entry->id),
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
        ];
        $errors = (new \ilMail($senderId))->enqueue(
            implode(',', $logins),
            '',
            '',
            MailText::fill(self::text($this->plugin, 'subject'), $values),
            MailText::fill(self::text($this->plugin, 'body'), $values),
            []
        );
        return $errors === [];
    }
}
