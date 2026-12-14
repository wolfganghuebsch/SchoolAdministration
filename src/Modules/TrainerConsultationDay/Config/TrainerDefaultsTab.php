<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\BookingSetupGui;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\NeutralSalutation;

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
        return $this->form([
            'defaults' => $field->section([
                'login' => $radio->withRequired(true)
                    ->withValue(in_array($current, BookingSetup::LOGIN_TARGETS, true) ? $current : BookingSetup::LOGIN_VIEW),
            ], $this->txt('cfg_tab_trainerdefaults')),
            'letters' => $field->section([
                'salutation' => $field->text($this->txt('tcd_neutral_salutation'), $this->txt('tcd_neutral_salutation_admin_info'))
                    ->withRequired(true)->withMaxLength(255)
                    ->withValue(NeutralSalutation::resolve('', NeutralSalutation::administration(), $this->txt('tcd_neutral_salutation_default'))),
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
        (new Settings())->set(NeutralSalutation::SETTING, trim((string) ($data['letters']['salutation'] ?? '')));
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
