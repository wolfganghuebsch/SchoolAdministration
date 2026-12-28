<?php

declare(strict_types=1);

namespace SchoolAdministration\Events;

use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\PollTexts;

/**
 * Reminder of an appointment of tab "Termine" (user decision 2026-12-18):
 * one ILIAS mail "… Tage vorher" from the account of the person who made
 * the appointment to all members of the groups/courses ticked for it
 * (since 2026-12-27; before: all linked ones), everybody in Bcc. Texts are text
 * blocks in Administration › General › Mailtexte. Demo objects send nothing.
 */
final class EventMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /**
     * Groups/courses the reminder goes to: those ticked for the appointment and
     * still linked with the object. A linked group that is the school calendar
     * is ticked as "Schulkalender".
     *
     * @param list<string> $targets ticked calendars
     * @param list<int>    $groups  linked groups/courses
     * @return list<int>
     */
    public static function reminderGroups(array $targets, array $groups, int $schoolRef): array
    {
        $refs = array_map(static fn(string $t): int => $t === EventCalendar::SCHOOL ? $schoolRef : EventCalendar::refOf($t), $targets);
        return array_values(array_unique(array_filter($refs, static fn(int $r): bool => $r > 0 && in_array($r, $groups, true))));
    }

    /**
     * @param list<int> $refIds
     * @return list<int> all members (also tutors and admins) of the groups/courses that still exist
     */
    public static function members(array $refIds): array
    {
        $ids = [];
        foreach ($refIds as $refId) {
            if (!\ilObject::_exists($refId, true) || \ilObject::_isInTrash($refId)) {
                continue;
            }
            foreach (\ilParticipants::getInstance($refId)->getParticipants() as $usrId) {
                $ids[(int) $usrId] = true;
            }
        }
        return array_keys($ids);
    }

    /** @return int number of persons the mail went to */
    public function remind(Event $event): int
    {
        $senderId = $event->createdBy;
        if (\SchoolAdministration\Demo\Demo::isDemo($event->objId) || \ilObjUser::_lookupLogin($senderId) === '') {
            return 0;
        }
        $repo = new EventRepository($this->db);
        $groups = self::reminderGroups(array_map('strval', array_keys($repo->targets($event->id))), $repo->groups($event->objId), EventCalendar::schoolRef());
        $bcc = [];
        foreach (self::members($groups) as $usrId) {
            $login = (string) \ilObjUser::_lookupLogin($usrId);
            if ($login !== '' && $usrId !== $senderId) {
                $bcc[] = $login;
            }
        }
        if ($bcc === []) {
            return 0;
        }
        $texts = new PollTexts($this->db, $this->plugin);
        $values = self::values($event, $senderId);
        // ILIAS needs a recipient in "To": the sender (a copy for her inbox), everybody else in Bcc
        $errors = (new \ilMail($senderId))->enqueue(
            (string) \ilObjUser::_lookupLogin($senderId),
            '',
            implode(',', $bcc),
            TextBlocks::fill($texts->get('mail_event_subject'), $values),
            TextBlocks::fill($texts->get('mail_event_body'), $values),
            []
        );
        return $errors === [] ? count($bcc) : 0;
    }

    /** @return array<string, string> placeholders of the mail texts */
    public static function values(Event $event, int $senderId): array
    {
        $name = \ilObjUser::_lookupName($senderId);
        return [
            'Titel' => $event->title,
            'Datum' => $event->periodText(),
            'Ort' => $event->location !== '' ? $event->location : '–',
            'Beschreibung' => $event->description,
            'Klasse' => \ilObjSchoolAdministration::lookupClassTitle($event->objId),
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
        ];
    }
}
