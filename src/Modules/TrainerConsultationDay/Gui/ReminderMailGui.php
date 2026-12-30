<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Import\StandardField as F;
use SchoolAdministration\Letters\EmptyHint;
use SchoolAdministration\Letters\Placeholders;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookedBy;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\MailDefaults;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\ReminderMerge;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\UserMailSender;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\NeutralSalutation;
use SchoolAdministration\Recipients\Recipient;

/**
 * "Send reminder mail …" from the overview: one e-mail per letter (same
 * grouping, values, accounts and codes as the printed letter) to the
 * companies without a booking that have an e-mail address. Sent like the
 * core account mail with the password (ilMimeMail, external only, no copy
 * in any mailbox), from the main e-mail address of the sending user.
 * Accounts never used get a new start password, set only after the mail was
 * sent; it is only in the mail, never stored, logged or shown.
 */
final class ReminderMailGui
{
    public const SEND_COMMANDS = ['reminderMail', 'reminderSend'];
    public const TEXT_COMMANDS = ['reminderText', 'saveReminderText', 'previewReminderText'];
    public const COMMANDS = [...self::SEND_COMMANDS, ...self::TEXT_COMMANDS];
    /** Where "Back" / "Cancel" lead: "overview" (step 5) or "view" (the view of the object). */
    public const PARAM_BACK = 'xsa_back';
    private const FORM_ID = 'xsa_reminder';
    private const POST_ALSO_BOOKED = 'also_booked';
    private const DUMMY_PASSWORD = '••••••••';

    private \ILIAS\DI\Container $dic;
    private ?bool $accounts = null;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
    }

    public function execute(string $command): string
    {
        if (!$this->gui->mayWrite()) {
            $this->back();
        }
        // outdated accounts (new data): their access data would be wrong
        if (in_array($command, self::SEND_COMMANDS, true) && $this->usesAccounts()
            && \SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess::isOutdated($this->gui->getEntry()->id)) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->txt('rem_outdated'), true);
            $this->back();
        }
        return match ($command) {
            'reminderSend' => $this->send(),
            default => $this->confirm(),
        };
    }

    // ---------------------------------------------------------------------
    // Links back to the overview
    // ---------------------------------------------------------------------

    /** "overview" on step 5 (and pages coming from there), else "view". */
    public static function backParam(): string
    {
        global $DIC;
        if ($DIC->ctrl()->getCmd() === 'bookingOverview') {
            return 'overview';
        }
        $query = $DIC->http()->wrapper()->query();
        return $query->has(self::PARAM_BACK) && $query->retrieve(self::PARAM_BACK, $DIC->refinery()->kindlyTo()->string()) === 'overview'
            ? 'overview' : 'view';
    }

    public static function backLink(\ilSchoolAdministrationEntryGUI $gui): string
    {
        global $DIC;
        return $DIC->ctrl()->getLinkTarget($gui, self::backParam() === 'overview' ? 'bookingOverview' : 'showEntry');
    }

    /** Link to a command of the reminder, keeping where "Back" leads. */
    public static function link(\ilSchoolAdministrationEntryGUI $gui, string $command): string
    {
        global $DIC;
        $DIC->ctrl()->setParameter($gui, self::PARAM_BACK, self::backParam());
        $link = $DIC->ctrl()->getLinkTarget($gui, $command);
        $DIC->ctrl()->setParameter($gui, self::PARAM_BACK, null);
        return $link;
    }

    private function back(): never
    {
        $this->dic->ctrl()->redirectToURL(self::backLink($this->gui));
        exit;
    }

    // ---------------------------------------------------------------------
    // Confirmation and sending
    // ---------------------------------------------------------------------

    /**
     * Core confirmation: "N recipients, M without e-mail (get nothing)",
     * "also to companies with a booking" (off), preview of the first mail
     * with a dummy password, "Send" (primary) and "Cancel".
     */
    private function confirm(): string
    {
        $s = $this->settings();
        [$subject, $body] = $this->texts($s);
        $mails = $this->mails($subject . "\n" . $body, false);
        $open = array_values(array_filter($mails, static fn(array $m) => !$m['booked']));
        $withMail = array_values(array_filter($open, static fn(array $m) => $m['email'] !== ''));
        $booked = count(array_filter($mails, static fn(array $m) => $m['booked'] && $m['email'] !== ''));

        $this->dic->ctrl()->setParameter($this->gui, self::PARAM_BACK, self::backParam());
        $form = new \ilPropertyFormGUI();
        $form->setId(self::FORM_ID);
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'reminderSend'));
        $this->dic->ctrl()->setParameter($this->gui, self::PARAM_BACK, null);
        $form->setTitle($this->txt('rem_send_title'));
        $form->setDescription($this->txt('rem_send_info'));

        $from = new \ilNonEditableValueGUI($this->txt('rem_sender'), '', true);
        $sender = UserMailSender::forUser($this->dic->user());
        $from->setValue($this->e($sender !== null ? $sender->getFromName() . ' <' . $sender->getFromAddress() . '>' : $this->txt('rem_no_sender')));
        $from->setInfo($this->e($this->txt('rem_sender_info')));
        $form->addItem($from);

        $count = new \ilNonEditableValueGUI($this->txt('rem_recipients'), '', true);
        $count->setValue($this->e(sprintf($this->txt('rem_recipients_value'), count($withMail), count($open) - count($withMail))));
        $count->setInfo($this->e($this->txt('rem_recipients_info')));
        $form->addItem($count);

        $also = new \ilCheckboxInputGUI($this->txt('rem_also_booked'), self::POST_ALSO_BOOKED);
        $also->setInfo($this->e(sprintf($this->txt('rem_also_booked_info'), $booked)));
        $form->addItem($also);

        $preview = new \ilCustomInputGUI($this->txt('rem_preview'));
        $preview->setInfo($this->e($this->txt('rem_preview_info')));
        $preview->setHtml($this->previewOf($subject, $body, $mails));
        $form->addItem($preview);

        // core form without own buttons; "Send" as primary button of that form
        $buttons = '<p><button type="submit" form="form_' . self::FORM_ID . '" name="cmd[reminderSend]" class="btn btn-primary">'
            . $this->e($this->txt('rem_send')) . '</button> '
            . $this->dic->ui()->renderer()->render($this->dic->ui()->factory()->button()->standard($this->dic->language()->txt('cancel'), self::backLink($this->gui)))
            . '</p>';
        return $this->emptyHint($subject, $body, $withMail) . $form->getHTML() . $buttons;
    }

    /**
     * The first mail (first company without a booking with e-mail, else
     * the first with e-mail) with these texts, password "••••••••".
     *
     * @param list<array<string, mixed>>|null $mails
     */
    public function previewOf(string $subject, string $body, ?array $mails = null): string
    {
        $mails ??= $this->mails($subject . "\n" . $body, false);
        $withMail = array_values(array_filter($mails, static fn(array $m) => $m['email'] !== ''));
        $open = array_values(array_filter($withMail, static fn(array $m) => !$m['booked']));
        $first = $open[0] ?? $withMail[0] ?? null;
        if ($first === null) {
            return $this->e($this->txt('rem_preview_none'));
        }
        return '<pre style="white-space:pre-wrap">' . $this->e(
            $this->txt('rem_preview_to') . ' ' . $first['email'] . "\n"
            . $this->txt('tcd_mail_subject') . ': ' . $this->fill($subject, $first, self::DUMMY_PASSWORD) . "\n\n"
            . $this->fill($body, $first, self::DUMMY_PASSWORD)
        ) . '</pre>';
    }

    /** Sends the mails; ONE message with the number and the companies without e-mail. */
    private function send(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $alsoBooked = $post->has(self::POST_ALSO_BOOKED);
        if (\SchoolAdministration\Demo\Demo::isDemo($this->gui->getEntry()->objId)) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->txt('demo_no_mails'), true);
            $this->back();
        }
        $sender = UserMailSender::forUser($this->dic->user());
        if ($sender === null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->txt('rem_no_sender'), true);
            $this->back();
        }
        $s = $this->settings();
        [$subject, $body] = $this->texts($s);
        $sent = 0;
        $failed = 0;
        $noMail = [];
        foreach ($this->mails($subject . "\n" . $body, true) as $m) {
            if ($m['booked'] && !$alsoBooked) {
                continue;
            }
            if ($m['email'] === '') {
                $noMail[] = $m['name'];
                continue;
            }
            // failed: no password was set, the account keeps its old one
            $this->deliver($sender, $subject, $body, $m) ? $sent++ : $failed++;
        }
        if ($sent > 0) {
            $s->reminderSent = time();
            (new DaySettingsRepository($this->dic->database()))->save($s);
        }
        $text = sprintf($this->txt($sent === 1 ? 'rem_sent_one' : 'rem_sent'), $sent);
        if ($failed > 0) {
            $text .= ' ' . sprintf($this->txt('rem_failed'), $failed);
        }
        if ($noMail !== []) {
            sort($noMail, SORT_NATURAL | SORT_FLAG_CASE);
            $text .= ' ' . sprintf($this->txt('rem_no_mail'), $this->e(implode(', ', array_unique($noMail))));
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($failed > 0 ? 'info' : 'success', $text, true);
        $this->back();
    }

    /** Sends one mail; the planned start password is set only after it was sent. */
    public function deliver(UserMailSender $sender, string $subject, string $body, array $m): bool
    {
        try {
            $mail = new \ilMimeMail();
            $mail->From($sender);
            $mail->To($m['email']);
            $mail->Subject($this->fill($subject, $m, $m['password']), true);
            $mail->Body($this->fill($body, $m, $m['password']));
            $ok = $mail->Send();
        } catch (\Throwable) {
            $ok = false;
        }
        if ($ok && $m['password'] !== null) {
            (new AccountService($this->dic->database()))->setStartPassword($m['usrId'], $m['password']);
        }
        return $ok;
    }

    /**
     * One mail per letter: recipient, e-mail (valid or ''), booked or not,
     * the planned start password (only with $passwords).
     *
     * @return list<array{letter: \SchoolAdministration\Letters\Letter, key: string, recipient: Recipient, usrId: int, password: ?string, email: string, name: string, booked: bool}>
     */
    public function mails(string $text, bool $passwords): array
    {
        $letters = (new LettersGui($this->gui, $this->plugin))->mailLetters($text, $passwords);
        $setup = (new BookingSetupRepository($this->dic->database()))->get($this->gui->getEntry()->id);
        $recipients = array_column($letters, 'recipient', 'key');
        $bookedBy = BookedBy::ofEntry($this->dic->database(), $this->gui->getEntry()->id, $recipients);
        $booked = [];
        foreach (BookingPool::get($setup->poolRefId)?->getReservations() ?? [] as $r) {
            $booked += array_flip($bookedBy->keys((int) $r['user_id'], (string) \ilObjUser::_lookupEmail((int) $r['user_id'])));
        }
        $mails = [];
        foreach ($letters as $l) {
            $email = trim($l['recipient']->getEmail());
            $valid = $email !== '' && \ilUtil::is_email($email);
            $company = trim($l['recipient']->get(F::COMPANY->value));
            $mails[] = $l + [
                'email' => $valid ? $email : '',
                'name' => $company !== '' ? $company : $l['recipient']->getDisplayName(),
                'booked' => isset($booked[$l['key']]),
            ];
        }
        return $mails;
    }

    /**
     * Fields of the texts without a value and the recipients concerned, '' if there are none.
     *
     * @param list<array<string, mixed>> $mails
     */
    public function emptyHint(string $subject, string $body, array $mails): string
    {
        $empty = [];
        foreach ($mails as $m) {
            foreach (ReminderMerge::emptyFields($subject . "\n" . $body, $m['letter'], $m['recipient'], $this->overrides($m, null)) as $name) {
                $empty[$name][] = $m['name'];
            }
        }
        $gaps = EmptyHint::text($empty, count($mails), $this->txt(...));
        return $gaps === '' ? '' : $this->dic->ui()->renderer()->render(
            $this->dic->ui()->factory()->messageBox()->info($this->e(sprintf($this->txt('ltr_empty_mail'), $gaps)))
        );
    }

    /** The text of one mail; $password: the new start password, else the text for used accounts. */
    private function fill(string $text, array $m, ?string $password): string
    {
        return ReminderMerge::fill($text, $m['letter'], $m['recipient'], $this->overrides($m, $password));
    }

    /** @return array<string, string> fields of the mail that do not come from the letter */
    private function overrides(array $m, ?string $password): array
    {
        $s = $this->settings();
        $accounts = $this->usesAccounts();
        // [Login-Adresse] / [Registrierungslink]: the short address of the administration, as in the letter
        // the mail is always neutral: [Anrede-Brief] never says "Frau" / "Herr"
        $overrides = [
            Placeholders::REPLY_TO => trim($s->replyTo) !== '' ? trim($s->replyTo) : '–',
            Placeholders::SALUTATION => NeutralSalutation::forDay($s, $this->plugin),
        ];
        if ($accounts) {
            $overrides[Placeholders::START_PASSWORD] = $password ?? ($m['usrId'] > 0 ? $this->txt('rem_pw_used') : '');
        }
        return $overrides;
    }

    /** @return array{0: string, 1: string} subject and body (saved, else the default) */
    private function texts(DaySettings $s): array
    {
        $mail = DaySettings::INVITATION;
        return [
            $s->subjects[$mail] ?? MailDefaults::text($this->plugin, $mail, 'subject', $s->inviteBy),
            $s->bodies[$mail] ?? MailDefaults::text($this->plugin, $mail, 'body', $s->inviteBy),
        ];
    }

    // ---------------------------------------------------------------------
    // For the overview and the text form
    // ---------------------------------------------------------------------

    /** "last sent on <date>" or ''. */
    public function lastSent(): string
    {
        $time = $this->settings()->reminderSent;
        return $time > 0
            ? sprintf($this->txt('rem_last_sent'), \ilDatePresentation::formatDate(new \ilDateTime($time, IL_CAL_UNIX)))
            : '';
    }

    /**
     * Fields of the mail below the form: same names as in the letter template.
     *
     * @param list<string> $first fields only this mail has
     */
    public function fieldList(array $first = []): string
    {
        $header = (new SourceRepository($this->dic->database()))->getReferenceHeader($this->gui->getEntry()->id) ?? [];
        $accounts = $this->usesAccounts();
        $names = array_values(array_unique([
            ...$first,
            ...Placeholders::fieldList($header, $accounts),
            ...array_keys(ReminderMerge::TRAINEE_NAMES),
            $this->settings()->forParents() ? ReminderMerge::PARENTS_NAME : ReminderMerge::COMPANY_NAME,
        ]));
        $codes = static fn(array $list) => implode(' ', array_map(
            static fn(string $n) => '<code>[' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . ']</code>',
            $list
        ));
        return '<h3>' . $this->e($this->txt('tcd_mail_placeholders')) . '</h3>'
            . '<p>' . $codes($names) . '</p>'
            . '<p>' . $this->e($this->txt('tcd_mail_block_info')) . ' ' . $codes([ReminderMerge::BLOCK_START, ReminderMerge::BLOCK_END]) . '</p>';
    }

    private function usesAccounts(): bool
    {
        return $this->accounts ??= (new LettersGui($this->gui, $this->plugin))->usesAccounts();
    }

    private function settings(): DaySettings
    {
        return (new DaySettingsRepository($this->dic->database()))->get($this->gui->getEntry()->id);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
