<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;

/**
 * Invitation and reminder of a poll: ILIAS mail from the account of the
 * sender (it shows in her "Gesendet") to the teachers of the Kollegium;
 * texts from Administration › General › Umfragen (text blocks).
 */
final class PollMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /**
     * Who votes: the teachers of the Kollegium with "write" on the object.
     *
     * @return list<int>
     */
    public static function voters(\ilDBInterface $db, int $objId, int $refId): array
    {
        global $DIC;
        $voters = [];
        foreach (array_keys((new TeacherRepository($db, $objId))->all()) as $usrId) {
            if ($refId > 0 && \ilObjUser::_lookupLogin((int) $usrId) !== '' && $DIC->access()->checkAccessOfUser((int) $usrId, 'write', '', $refId)) {
                $voters[] = (int) $usrId;
            }
        }
        return $voters;
    }

    /**
     * @param 'invite'|'remind' $kind
     * @param list<int> $userIds
     * @return int number of persons the mail went to
     */
    public function send(string $kind, int $senderId, Poll $poll, int $refId, array $userIds): int
    {
        $logins = [];
        foreach (array_unique($userIds) as $usrId) {
            $login = (string) \ilObjUser::_lookupLogin($usrId);
            if ($login !== '' && $usrId !== $senderId) {
                $logins[] = $login;
            }
        }
        if ($logins === [] || \ilObjUser::_lookupLogin($senderId) === '' || \SchoolAdministration\Demo\Demo::isDemo($poll->objId)) {
            return 0;
        }
        $texts = new PollTexts($this->db, $this->plugin);
        $values = self::values($poll, $refId, $senderId);
        // one mail, the teachers in "To" (they all see the result anyway)
        $errors = (new \ilMail($senderId))->enqueue(
            implode(',', $logins),
            '',
            '',
            TextBlocks::fill($texts->get('mail_' . $kind . '_subject'), $values),
            TextBlocks::fill($texts->get('mail_' . $kind . '_body'), $values),
            []
        );
        return $errors === [] ? count($logins) : 0;
    }

    /** @return list<int> voters who have not voted yet */
    public static function open(array $voters, array $answers): array
    {
        return array_values(array_filter($voters, static fn(int $id): bool => !isset($answers[$id])));
    }

    /** @return array<string, string> placeholders of the mail texts */
    public static function values(Poll $poll, int $refId, int $senderId): array
    {
        \SchoolAdministration\Config\PublicLinks::ensureHttpPath();
        $name = \ilObjUser::_lookupName($senderId);
        return [
            'Frage' => $poll->question,
            'Klasse' => \ilObjSchoolAdministration::lookupClassTitle($poll->objId),
            'Datum' => $poll->deadline !== null ? date('d.m.Y', (int) strtotime($poll->deadline)) : '–',
            'Link' => \ilLink::_getStaticLink($refId, 'xsa'),
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
        ];
    }
}
