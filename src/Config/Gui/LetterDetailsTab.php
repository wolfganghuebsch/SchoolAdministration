<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\LettersGui;

/**
 * Sub tab "General › Letter details": school-wide values for the letters
 * of all modules (name of the school, short ILIAS address).
 */
final class LetterDetailsTab extends ConfigTab
{
    public function getId(): string
    {
        return 'letterdetails';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            default => $this->render($this->buildForm()),
        };
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $settings = new Settings();
        return $this->form([
            'name' => $field->text($this->txt('cfg_school_name'), $this->txt('cfg_school_name_info'))
                ->withMaxLength(255)
                ->withValue($settings->get(LettersGui::SCHOOL_SETTING)),
            'address' => $field->text($this->txt('cfg_letter_address'), $this->txt('cfg_letter_address_info'))
                ->withMaxLength(100)
                ->withValue($settings->get(PublicLinks::LETTER_ADDRESS_SETTING)),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $settings = new Settings();
        $settings->set(LettersGui::SCHOOL_SETTING, trim((string) ($data['name'] ?? '')));
        $settings->set(PublicLinks::LETTER_ADDRESS_SETTING, PublicLinks::shortAddress((string) ($data['address'] ?? '')));
        $this->success('cfg_school_saved');
        $this->redirect('show');
    }
}
