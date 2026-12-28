<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Cron\BookingMailsJob;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\ConsentMailer;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\MailDefaults;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\MailText;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;

/**
 * Module tab "Trainer consultation day" > "Mails": the installation-wide
 * part of the booking mails (cron job for reminders and bookings made in
 * the core pool list) and the default text of the invitation by e-mail.
 * The other mail texts and switches are set per consultation
 * day (Settings > Notifications), not here.
 */
final class TrainerMailsTab extends ConfigTab
{
    public function getId(): string
    {
        return 'trainermails';
    }

    public function execute(string $action): string
    {
        if ($action === 'save') {
            return $this->save();
        }
        return $this->render($this->inviteForm()) . $this->cronStatus(BookingMailsJob::ID, $this->txt('cron_booking_mails'))
            . '<p>' . $this->e($this->txt('cron_booking_mails_info')) . '</p>';
    }

    /** Default of the invitation by e-mail for every day; an empty field brings back the text of the plugin. */
    private function inviteForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $text = fn(string $part): string => MailDefaults::text($this->plugin, DaySettings::INVITE, $part, DaySettings::BY_MAIL);
        $consent = fn(string $part): string => ConsentMailer::text($this->plugin, $part);
        $invite = fn(string $title): \ILIAS\UI\Component\Input\Field\Section => $field->section([
            'subject' => $field->text($this->txt('tcd_mail_subject'), $this->txt('tcd_mail_subject_info'))->withMaxLength(255)->withValue($text('subject')),
            'body' => $field->textarea($this->txt('tcd_mail_body'), $this->txt('cfg_tcd_invite_body_info'))->withValue($text('body')),
        ], $title, $this->txt('cfg_tcd_invite_info'));
        return $this->form([
            'invite' => $invite($this->txt('cfg_tcd_invite_companies')),
            'families' => Audience::within(Audience::PARENTS, fn() => $invite($this->txt('cfg_tcd_invite_families'))),
            'consent' => $field->section([
                'subject' => $field->text($this->txt('tcd_mail_subject'))->withMaxLength(255)->withValue($consent('subject')),
                'body' => $field->textarea($this->txt('tcd_mail_body'), $this->txt('cfg_tcd_consent_body_info'))->withValue($consent('body')),
            ], $this->txt('tcd_mail_consent'), $this->txt('cfg_tcd_consent_info')),
        ]);
    }

    /** @param array<string, ?string> $data subject and body */
    private function saveInvite(array $data): void
    {
        foreach (['subject' => MailDefaults::INVITE_SUBJECT, 'body' => MailDefaults::INVITE_BODY] as $part => $setting) {
            $value = trim(str_replace("\r\n", "\n", (string) ($data[$part] ?? '')));
            $default = trim(MailText::lineBreaks($this->txt(MailDefaults::key(DaySettings::INVITE, $part, DaySettings::BY_MAIL))));
            // unchanged: nothing stored, the text keeps following the language
            (new Settings())->set(Audience::setting($setting), $value === $default ? '' : $value);
        }
    }

    private function save(): string
    {
        $form = $this->inviteForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $this->saveInvite($data['invite']);
        Audience::within(Audience::PARENTS, fn() => $this->saveInvite($data['families']));
        foreach (['subject' => ConsentMailer::SUBJECT, 'body' => ConsentMailer::BODY] as $part => $setting) {
            $value = trim(str_replace("\r\n", "\n", (string) ($data['consent'][$part] ?? '')));
            (new Settings())->set($setting, $value === trim(ConsentMailer::defaultText($this->plugin, $part)) ? '' : $value);
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
