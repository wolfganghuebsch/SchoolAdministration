<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Notify;

/**
 * Sender of the reminder mail: the ILIAS user who sends it, with the main
 * e-mail address of the profile (not the second one) as "From" and
 * "Reply-To" and the full name. The technical sender (envelope) of the mail
 * administration is kept if one is set.
 */
final class UserMailSender implements \ilMailMimeSender
{
    public function __construct(
        private readonly string $email,
        private readonly string $name,
        private readonly string $envelopeFrom = ''
    ) {
    }

    public static function forUser(\ilObjUser $user): ?self
    {
        global $DIC;
        $email = trim($user->getEmail());
        if ($email === '' || !\ilUtil::is_email($email)) {
            return null;
        }
        return new self($email, trim($user->getFullname()), (string) $DIC->settings()->get('mail_system_usr_env_from_addr', ''));
    }

    public function hasReplyToAddress(): bool
    {
        return true;
    }

    public function getReplyToAddress(): string
    {
        return $this->email;
    }

    public function getReplyToName(): string
    {
        return $this->name;
    }

    public function hasEnvelopFromAddress(): bool
    {
        return $this->envelopeFrom !== '';
    }

    public function getEnvelopFromAddress(): string
    {
        return $this->envelopeFrom;
    }

    public function getFromAddress(): string
    {
        return $this->email;
    }

    public function getFromName(): string
    {
        return $this->name;
    }
}
