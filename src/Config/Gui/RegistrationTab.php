<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoCodes;

/**
 * "Accounts & access" > "Registration / codes": what the mode
 * "registration with code" needs from ILIAS (core registration with
 * codes, company role). The codes themselves are created per object
 * (Set up booking), so there is nothing to set here.
 */
final class RegistrationTab extends ConfigTab
{
    public function getId(): string
    {
        return 'registration';
    }

    public function execute(string $action): string
    {
        $yesNo = fn(bool $v) => $this->e($this->lng($v ? 'yes' : 'no'));
        $codes = PublicLinks::registrationWithCodes();
        $role = (new AutoCodes($this->dic->database()))->companyRole() !== null;
        $html = $this->render($this->ui->listing()->descriptive([
            $this->txt('cfg_reg_codes') => $yesNo($codes),
            $this->txt('cfg_reg_role') => $yesNo($role),
        ]));
        if (!$codes) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('tp_warn_registration')));
        }
        if (!$role) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('tp_warn_role')));
        }
        return $html;
    }
}
