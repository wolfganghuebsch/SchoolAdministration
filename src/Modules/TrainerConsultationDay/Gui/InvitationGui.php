<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\MailDefaults;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\UserMailSender;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\InvitationState;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\InvitationLog;
use SchoolAdministration\UI\Intro;

/**
 * Step "4. E-mail" of a day that invites by e-mail (user decision
 * 2026-12-25): the text of the mail with a preview, and "Preview & send".
 * One mail per invitation with the same values, accounts and codes as a
 * printed letter, sent like the reminder mail (ReminderMailGui) from the
 * main e-mail address of the sending user. Every invitation sent is
 * remembered (InvitationLog): sending again only takes the others, unless
 * asked otherwise. Never sent without the access of step 3.
 */
final class InvitationGui
{
    public const TEXT_COMMANDS = ['inviteText', 'saveInviteText', 'previewInviteText'];
    public const SEND_COMMANDS = ['invite', 'inviteConfirm', 'inviteSend'];
    public const COMMANDS = [...self::TEXT_COMMANDS, ...self::SEND_COMMANDS];

    /** Field of the text: user name and password, or the registration code, as set in step 3. */
    public const ACCESS_FIELD = 'Zugangsdaten';
    private const POST_AGAIN = 'invite_again';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private int $entryId;
    private ReminderMailGui $mailer;
    private StepStatus $status;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->entryId = $gui->getEntry()->id;
        $this->mailer = new ReminderMailGui($gui, $plugin);
        $this->status = new StepStatus($gui, $plugin);
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'saveInviteText' => $this->saveText(),
            'previewInviteText' => $this->previewText(),
            'invite' => $this->showSend(),
            'inviteConfirm' => $this->confirm(),
            'inviteSend' => $this->send(),
            default => $this->showText(),
        };
    }

    // ---------------------------------------------------------------------
    // Sub tab "Mail text"
    // ---------------------------------------------------------------------

    private function textForm(): \ilPropertyFormGUI
    {
        [$subjectText, $bodyText] = $this->texts();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'saveInviteText'));
        $form->setTitle($this->txt('tcd_mail_invite'));
        $subject = new \ilTextInputGUI($this->txt('tcd_mail_subject'), 'subject');
        $subject->setInfo($this->txt('tcd_mail_subject_info'));
        $subject->setRequired(true);
        $subject->setMaxLength(255);
        $subject->setValue($subjectText);
        $form->addItem($subject);
        $body = new \ilTextAreaInputGUI($this->txt('tcd_mail_body'), 'body');
        $body->setInfo($this->txt('tcd_mail_invite_body_info'));
        $body->setRequired(true);
        $body->setRows(20);
        $body->setValue($bodyText);
        $form->addItem($body);
        if ($this->locked()) {
            $subject->setDisabled(true);
            $body->setDisabled(true);
            return $form;
        }
        $form->addCommandButton('saveInviteText', $this->dic->language()->txt('save'));
        $form->addCommandButton('previewInviteText', $this->txt('rem_preview_button'));
        return $form;
    }

    private function showText(?\ilPropertyFormGUI $form = null, string $preview = ''): string
    {
        $html = $this->lockBox() . Intro::html($this->plugin, 'tcd_invite_text_info')
            . ($form ?? $this->textForm())->getHTML();
        if ($preview !== '') {
            $html .= $this->render($this->ui->panel()->standard($this->txt('rem_preview'), $this->ui->legacy(
                '<p>' . $this->e($this->txt('rem_preview_unsaved')) . '</p>' . $preview
            )));
        }
        return $html . $this->mailer->fieldList([self::ACCESS_FIELD])
            . '<p>' . $this->render($this->ui->button()->primary($this->txt('step4_to_preview'), $this->link('invite'))) . '</p>';
    }

    private function saveText(): string
    {
        $form = $this->textForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->showText($form);
        }
        $s = $this->settings();
        $s->subjects[DaySettings::INVITE] = MailDefaults::changed($this->plugin, DaySettings::INVITE, 'subject', $s->inviteBy, trim((string) $form->getInput('subject')));
        $s->bodies[DaySettings::INVITE] = MailDefaults::changed($this->plugin, DaySettings::INVITE, 'body', $s->inviteBy, (string) $form->getInput('body'));
        (new DaySettingsRepository($this->dic->database()))->save($s);
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'));
        $this->redirect('inviteText');
    }

    /** The typed text with the data of the first invitation; nothing is saved. */
    private function previewText(): string
    {
        $form = $this->textForm();
        $ok = $form->checkInput();
        $form->setValuesByPost();
        if (!$ok) {
            return $this->showText($form);
        }
        return $this->showText($form, $this->mailer->previewOf(
            trim((string) $form->getInput('subject')),
            $this->withAccess(str_replace("\r\n", "\n", (string) $form->getInput('body')))
        ));
    }

    // ---------------------------------------------------------------------
    // Sub tab "Preview & send"
    // ---------------------------------------------------------------------

    private function showSend(): string
    {
        $html = $this->lockBox() . Intro::html($this->plugin, 'tcd_invite_info');
        [$subject, $body] = $this->filled();
        $mails = $this->mails($subject . "\n" . $body, false);
        if ($mails === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('ltr_no_recipients'))
                ->withButtons([$this->ui->button()->standard($this->txt('step_2'), $this->link('sources'))])) . $this->status->next(4);
        }
        $groups = self::groups($mails);
        $sender = UserMailSender::forUser($this->dic->user());
        $ready = $this->accessReady();
        if (!$ready && !$this->locked()) {
            $html .= $this->render($this->ui->messageBox()->failure($this->e($this->txt('tcd_invite_no_access')))
                ->withButtons([$this->ui->button()->standard($this->txt('step_to_access'), $this->link('bookingSetup'))]));
        }

        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'inviteConfirm'));
        $form->setTitle($this->txt('tcd_sub_invite'));
        $form->setShowTopButtons(false);
        $from = new \ilNonEditableValueGUI($this->txt('rem_sender'), '', true);
        $from->setValue($this->e($sender !== null ? $sender->getFromName() . ' <' . $sender->getFromAddress() . '>' : $this->txt('rem_no_sender')));
        $from->setInfo($this->e($this->txt('rem_sender_info')));
        $form->addItem($from);
        $state = new \ilNonEditableValueGUI($this->txt('rem_recipients'), '', true);
        $state->setValue($this->e(sprintf($this->txt('tcd_invite_state'), count($groups['open']), count($groups['sent']), count($groups['no_mail']))));
        if ($groups['no_mail'] !== []) {
            $state->setInfo($this->e(sprintf($this->txt('rem_no_mail'), self::names($groups['no_mail']))));
        }
        $form->addItem($state);
        if ($groups['sent'] !== [] && !$this->locked()) {
            $again = new \ilCheckboxInputGUI($this->txt('tcd_invite_again'), self::POST_AGAIN);
            $again->setInfo($this->e($this->txt('tcd_invite_again_info')));
            $form->addItem($again);
        }
        $preview = new \ilCustomInputGUI($this->txt('rem_preview'));
        $preview->setInfo($this->e($this->txt('rem_preview_info')));
        $preview->setHtml($this->mailer->previewOf($subject, $body, $groups['open'] !== [] ? $groups['open'] : $mails));
        $form->addItem($preview);
        if ($ready && !$this->locked() && $sender !== null && ($groups['open'] !== [] || $groups['sent'] !== [])) {
            $form->addCommandButton('inviteConfirm', $this->txt('tcd_invite_send'));
        }
        if ($ready && !$this->locked()) {
            // before sending: what is missing, and in whose mail
            $html .= $this->mailer->emptyHint($subject, $body, $groups['open']);
        }
        return $html . $form->getHTML() . (new LettersGui($this->gui, $this->plugin))->lockButton() . $this->status->next(4);
    }

    /** Mails cannot be taken back: asks once more, with the number. */
    private function confirm(): string
    {
        $again = $this->again();
        $count = count($this->recipients(false, $again));
        if ($count === 0 || !$this->accessReady()) {
            $this->message('info', $this->txt($count === 0 ? 'tcd_invite_nobody' : 'tcd_invite_no_access'));
            $this->redirect('invite');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'inviteSend'));
        $confirm->setHeaderText($this->e(sprintf($this->txt('tcd_invite_confirm'), $count)
            . ($this->sendsTheRest() ? ' ' . $this->txt('tcd_invite_confirm_lock') : '')
            . DayClassesGui::openHint($this->plugin, $this->entryId)));
        if ($again) {
            $confirm->addHiddenItem(self::POST_AGAIN, '1');
        }
        $confirm->setConfirm($this->txt('rem_send'), 'inviteSend');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'invite');
        return $confirm->getHTML();
    }

    private function send(): never
    {
        if (strtoupper($this->dic->http()->request()->getMethod()) !== 'POST' || !$this->gui->mayWrite()) {
            $this->redirect('invite');
        }
        if (!$this->accessReady()) {
            $this->message('failure', $this->txt('tcd_invite_no_access'));
            $this->redirect('invite');
        }
        $log = new InvitationLog($this->dic->database());
        // demo object: like sent, but no mail and no new password
        if (Demo::isDemo($this->gui->getEntry()->objId)) {
            foreach ($this->recipients(false, $this->again()) as $m) {
                $log->add($this->entryId, $m['key']);
            }
            $this->lockIfAllSent();
            $this->message('info', $this->txt('demo_no_mails'));
            $this->redirect('invite');
        }
        $sender = UserMailSender::forUser($this->dic->user());
        if ($sender === null) {
            $this->message('failure', $this->txt('rem_no_sender'));
            $this->redirect('invite');
        }
        [$subject, $body] = $this->filled();
        $sent = 0;
        $failed = 0;
        foreach ($this->recipients(true, $this->again()) as $m) {
            if ($this->mailer->deliver($sender, $subject, $body, $m)) {
                $log->add($this->entryId, $m['key']);
                $sent++;
            } else {
                $failed++;
            }
        }
        if ($failed === 0) {
            $this->lockIfAllSent();
        }
        $text = sprintf($this->txt($sent === 1 ? 'rem_sent_one' : 'rem_sent'), $sent)
            . ($failed > 0 ? ' ' . sprintf($this->txt('rem_failed'), $failed) : '');
        $this->message($failed > 0 ? 'failure' : 'success', $text);
        $this->redirect('invite');
    }

    /** Everybody has an e-mail address: after this sending nobody is without an invitation. */
    private function sendsTheRest(): bool
    {
        [$subject, $body] = $this->filled();
        return self::groups($this->mails($subject . "\n" . $body, false))['no_mail'] === [];
    }

    /**
     * The last invitation is sent: the day locks itself, like "Als
     * verschickt markieren" by letter (user decision 2026-12-26). Not while
     * a mail failed or somebody has no e-mail address.
     */
    private function lockIfAllSent(): void
    {
        $db = $this->dic->database();
        [$sent, $total] = (new InvitationState($db))->invited($this->entryId);
        if (InvitationState::allSent($sent, $total)) {
            (new DayLock($db))->lock($this->entryId, (int) $this->dic->user()->getId());
        }
    }

    // ---------------------------------------------------------------------
    // Data
    // ---------------------------------------------------------------------

    /**
     * Who still gets an invitation, who has one, who has no e-mail address.
     *
     * @param list<array{email: string, sent: bool, name: string}> $mails
     * @return array{open: list<array>, sent: list<array>, no_mail: list<array>}
     */
    public static function groups(array $mails): array
    {
        $groups = ['open' => [], 'sent' => [], 'no_mail' => []];
        foreach ($mails as $m) {
            $groups[$m['sent'] ? 'sent' : ($m['email'] === '' ? 'no_mail' : 'open')][] = $m;
        }
        return $groups;
    }

    private static function names(array $mails): string
    {
        $names = array_values(array_unique(array_column($mails, 'name')));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return implode(', ', $names);
    }

    /** @return list<array> the invitations to send now */
    private function recipients(bool $passwords, bool $again): array
    {
        [$subject, $body] = $this->filled();
        $groups = self::groups($this->mails($subject . "\n" . $body, $passwords));
        $list = $again ? [...$groups['open'], ...$groups['sent']] : $groups['open'];
        return array_values(array_filter($list, static fn(array $m): bool => $m['email'] !== ''));
    }

    private function mails(string $text, bool $passwords): array
    {
        $log = (new InvitationLog($this->dic->database()))->get($this->entryId);
        return array_map(
            static fn(array $m): array => $m + ['sent' => isset($log[InvitationLog::hash($m['key'])])],
            $this->mailer->mails($text, $passwords)
        );
    }

    private function again(): bool
    {
        return $this->dic->http()->wrapper()->post()->has(self::POST_AGAIN);
    }

    /** Group, booking list and an up to date access for every invitation (step 3). */
    private function accessReady(): bool
    {
        return (new StepStatus($this->gui, $this->plugin))->state(3)['done'];
    }

    /** @return array{0: string, 1: string} subject and body as edited */
    private function texts(): array
    {
        $s = $this->settings();
        return [
            $s->subjects[DaySettings::INVITE] ?? MailDefaults::text($this->plugin, DaySettings::INVITE, 'subject', $s->inviteBy),
            $s->bodies[DaySettings::INVITE] ?? MailDefaults::text($this->plugin, DaySettings::INVITE, 'body', $s->inviteBy),
        ];
    }

    /** @return array{0: string, 1: string} subject and body with the access lines of step 3 */
    private function filled(): array
    {
        [$subject, $body] = $this->texts();
        return [$subject, $this->withAccess($body)];
    }

    private function withAccess(string $body): string
    {
        $accounts = (new LettersGui($this->gui, $this->plugin))->usesAccounts();
        return str_replace(
            '[' . self::ACCESS_FIELD . ']',
            str_replace('\n', "\n", $this->txt($accounts ? 'tcd_invite_access_accounts' : 'tcd_invite_access_code')),
            $body
        );
    }

    private function settings(): DaySettings
    {
        return (new DaySettingsRepository($this->dic->database()))->get($this->entryId);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** Only the lock: what is missing is on these pages anyway. */
    private function lockBox(): string
    {
        return $this->locked() ? $this->status->box(4, 'invite') : '';
    }

    /** "Mark as sent": nothing is sent or changed any more. */
    private function locked(): bool
    {
        return DayLock::lockedQuietly($this->entryId);
    }

    private function link(string $command): string
    {
        return $this->dic->ctrl()->getLinkTarget($this->gui, $command);
    }

    private function redirect(string $command): never
    {
        $this->dic->ctrl()->redirect($this->gui, $command);
        exit;
    }

    private function message(string $type, string $text): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
