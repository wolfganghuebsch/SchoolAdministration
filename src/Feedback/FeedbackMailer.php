<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\PollTexts;

/**
 * The answer to a message: ILIAS mail from the account of who answers. It
 * never quotes the message (it may name persons, and ILIAS may forward
 * mails to an external address).
 */
final class FeedbackMailer
{
    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    public function answer(Feedback $feedback, int $senderId): bool
    {
        $login = (string) \ilObjUser::_lookupLogin($feedback->usrId);
        if ($login === '' || trim($feedback->answer) === '') {
            return false;
        }
        $texts = new PollTexts($this->db, $this->plugin);
        $name = \ilObjUser::_lookupName($senderId);
        $values = [
            'Art' => $this->plugin->txt('fb_kind_' . $feedback->kind),
            'Datum' => date('d.m.Y', $feedback->created),
            'Stand' => $this->plugin->txt('fb_state_' . $feedback->state),
            'Antwort' => $feedback->answer,
            'Absender' => trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')),
        ];
        return (new \ilMail($senderId))->enqueue(
            $login,
            '',
            '',
            TextBlocks::fill($texts->get('mail_feedback_subject'), $values),
            TextBlocks::fill($texts->get('mail_feedback_body'), $values),
            []
        ) === [];
    }
}
