<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Installation-wide defaults of the accounts the plugin creates (Accounts
 * & access › Local accounts): which ILIAS questions after the login are
 * skipped and how the account is set up. Only core user API is used; the
 * ILIAS rules (password policy, required profile fields, terms of
 * service) stay in force for everything not set here.
 *
 * 1 skip the password change at the first login
 * 2 skip the profile questions (names filled in: "Betrieb" + company)
 * 3 hide the profile (no public profile, no contact requests, no chat)
 * 4 forward ILIAS mails to the e-mail address
 * 5 language of the account
 */
final class AccountDefaults
{
    public const SKIP_PASSWORD = 'acc_skip_password';
    public const SKIP_PROFILE = 'acc_skip_profile';
    public const HIDE_PROFILE = 'acc_hide_profile';
    public const MAIL_TO_EMAIL = 'acc_mail_to_email';
    public const LANGUAGE = 'acc_language';
    /** E-mail to the persons whose plugin accounts are deleted (default; automatic deletion uses it as is). */
    public const DELETE_MAIL = 'acc_delete_mail';
    public const LANGUAGES = ['de', 'en'];

    public function __construct(private readonly Settings $settings = new Settings())
    {
    }

    public function skipPassword(): bool
    {
        return $this->settings->getBool(self::SKIP_PASSWORD, false);
    }

    public function skipProfile(): bool
    {
        return $this->settings->getBool(self::SKIP_PROFILE, false);
    }

    public function hideProfile(): bool
    {
        return $this->settings->getBool(self::HIDE_PROFILE, true);
    }

    public function mailToEmail(): bool
    {
        return $this->settings->getBool(self::MAIL_TO_EMAIL, true);
    }

    public function deleteMail(): bool
    {
        return $this->settings->getBool(self::DELETE_MAIL, true);
    }

    public function language(): string
    {
        $lang = $this->settings->get(self::LANGUAGE, 'de');
        return in_array($lang, self::LANGUAGES, true) ? $lang : 'de';
    }

    public function save(bool $skipPassword, bool $skipProfile, bool $hideProfile, bool $mailToEmail, string $language, bool $deleteMail = true): void
    {
        $this->settings->setBool(self::DELETE_MAIL, $deleteMail);
        $this->settings->setBool(self::SKIP_PASSWORD, $skipPassword);
        $this->settings->setBool(self::SKIP_PROFILE, $skipProfile);
        $this->settings->setBool(self::HIDE_PROFILE, $hideProfile);
        $this->settings->setBool(self::MAIL_TO_EMAIL, $mailToEmail);
        $this->settings->set(self::LANGUAGE, in_array($language, self::LANGUAGES, true) ? $language : 'de');
    }

    /**
     * Names for a skipped profile question: only empty ones are filled
     * ("Betrieb" / company), what the trainer entered is kept.
     *
     * @return array{firstname: string, lastname: string}
     */
    public static function names(string $firstname, string $lastname, string $company, string $firstWord): array
    {
        $company = mb_substr(trim($company), 0, 80);
        return [
            'firstname' => trim($firstname) !== '' ? $firstname : $firstWord,
            'lastname' => trim($lastname) !== '' ? $lastname : ($company !== '' ? $company : $firstWord),
        ];
    }

    /**
     * Applies the defaults to a plugin account. $fresh: the account was
     * never used (new, or a start password is being printed): then the
     * questions are switched on again if they are not skipped, and the
     * language is set. Used accounts only get what is skipped or hidden.
     */
    public function apply(\ilObjUser $user, string $company, bool $fresh, string $firstWord): void
    {
        global $DIC;
        if ($this->skipPassword()) {
            $user->setPasswordPolicyResetStatus(false);
            if ($user->getLastPasswordChangeTS() === 0) {
                // ILIAS asks at the first login while no password change is noted
                $user->setLastPasswordChangeToNow();
            }
        } elseif ($fresh) {
            $user->setPasswordPolicyResetStatus(true);
        }

        if ($this->skipProfile()) {
            $names = self::names($user->getFirstname(), $user->getLastname(), $company, $firstWord);
            $user->setFirstname($names['firstname']);
            $user->setLastname($names['lastname']);
            $user->setFullName();
            $user->setProfileIncomplete(false);
            // no profile reminder (core "profile prompt") either
            (new \ILIAS\User\Profile\Prompt\Repository($DIC->database(), $DIC->language(), new \ilSetting('user')))
                ->updateLastUserPrompt($user->getId());
        } elseif ($fresh && (trim($user->getFirstname()) === '' || trim($user->getLastname()) === '')) {
            $user->setProfileIncomplete(true);
        }

        if ($fresh) {
            $user->setLanguage($this->language());
        }
        $user->update();

        if ($this->hideProfile()) {
            $user->setPref('public_profile', 'n');
            $user->setPref('bs_allow_to_contact_me', 'n');
            $user->setPref('chat_osc_accept_msg', 'n');
            $user->setPref('chat_broadcast_typing', 'n');
            $user->writePrefs();
        }

        if ($this->mailToEmail() && \ilUtil::is_email(trim($user->getEmail()))) {
            $options = new \ilMailOptions($user->getId());
            $options->setIncomingType(\ilMailOptions::INCOMING_BOTH);
            $options->updateOptions();
        }
    }
}
