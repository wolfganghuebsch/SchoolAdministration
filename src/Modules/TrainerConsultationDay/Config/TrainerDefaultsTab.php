<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\NeutralSalutation;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;
use SchoolAdministration\UI\Html;

/**
 * Module tab "Trainer consultation day" > "Defaults": installation-wide
 * defaults for new consultation days (each day can change them under
 * Set up booking). Moved here from "Areas".
 */
final class TrainerDefaultsTab extends ConfigTab
{
    public function getId(): string
    {
        return 'trainerdefaults';
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $options = [];
        foreach (BookingSetup::LOGIN_TARGETS as $target) {
            $options[$target] = $this->txt('bks_login_' . $target);
        }
        $current = (new Settings())->get(BookingSetupGui::DEFAULT_LOGIN_SETTING, BookingSetup::LOGIN_VIEW);
        $radio = $field->radio($this->txt('cfg_companies_login'), $this->txt('cfg_companies_login_info'));
        foreach ($options as $value => $label) {
            $radio = $radio->withOption($value, $label);
        }
        $salutation = fn(): string => NeutralSalutation::resolve('', NeutralSalutation::administration(), $this->txt('tcd_neutral_salutation_default'));
        $templates = array_column((new LetterTemplateRepository($this->dic->database(), TrainerConsultationDayModule::ID))->getAll(), 'title', 'id');
        $chosen = (new Settings())->getInt(EntryTemplates::PARENTS_SETTING);
        return $this->form([
            'defaults' => $field->section([
                'login' => $radio->withRequired(true)
                    ->withValue(in_array($current, BookingSetup::LOGIN_TARGETS, true) ? $current : BookingSetup::LOGIN_VIEW),
                'invite_by' => $field->radio($this->txt('cfg_tcd_invite_by'), $this->txt('cfg_tcd_invite_by_info'))
                    ->withOption(DaySettings::BY_LETTER, $this->txt('tcd_invite_by_letter'))
                    ->withOption(DaySettings::BY_MAIL, $this->txt('tcd_invite_by_mail'))
                    ->withRequired(true)
                    ->withValue(DaySettings::inviteBy((new Settings())->get(DaySettings::INVITE_BY_SETTING))),
            ], $this->txt('cfg_tab_trainerdefaults')),
            'letters' => $field->section([
                'salutation' => $field->text($this->txt('tcd_neutral_salutation'), $this->txt('tcd_neutral_salutation_admin_info'))
                    ->withRequired(true)->withMaxLength(255)
                    ->withValue($salutation()),
                'families' => $field->text($this->txt('cfg_tcd_salutation_families'), $this->txt('cfg_tcd_salutation_families_info'))
                    ->withRequired(true)->withMaxLength(255)
                    ->withValue(Audience::within(Audience::PARENTS, $salutation)),
                'template' => $field->select($this->txt('cfg_tcd_template_families'), Html::options($templates), $this->txt('cfg_tcd_template_families_info'))
                    ->withValue(isset($templates[$chosen]) ? $chosen : null),
            ], $this->txt('tcd_neutral_salutation_section')),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $login = (string) ($data['defaults']['login'] ?? '');
        (new Settings())->set(BookingSetupGui::DEFAULT_LOGIN_SETTING, in_array($login, BookingSetup::LOGIN_TARGETS, true) ? $login : BookingSetup::LOGIN_VIEW);
        (new Settings())->set(DaySettings::INVITE_BY_SETTING, DaySettings::inviteBy((string) ($data['defaults']['invite_by'] ?? '')));
        (new Settings())->set(NeutralSalutation::SETTING, trim((string) ($data['letters']['salutation'] ?? '')));
        Audience::within(
            Audience::PARENTS,
            static fn() => (new Settings())->set(Audience::setting(NeutralSalutation::SETTING), trim((string) ($data['letters']['families'] ?? '')))
        );
        (new Settings())->set(EntryTemplates::PARENTS_SETTING, (string) (int) ($data['letters']['template'] ?? 0));
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
