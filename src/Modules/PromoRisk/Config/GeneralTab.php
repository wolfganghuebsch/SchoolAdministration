<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\PromoRisk\PromoRiskSettings;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Gefährdung der Versetzung › Aufbewahrung: an entry with its
 * levels and letters is deleted a set number of days after its conference
 * date (default 365); the automatic deletion can be switched off.
 */
final class GeneralTab extends ConfigTab
{
    public function getId(): string
    {
        return 'prgeneral';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : Intro::html($this->plugin, 'pr_cfg_general_info') . $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new PromoRiskSettings();
        $field = $this->ui->input()->field();
        $keep = $field->optionalGroup([
            'days' => $field->numeric($this->txt('pr_keep_days'), $this->txt('pr_keep_days_info'))
                ->withRequired(true)->withValue($settings->keepDays())
                ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThan(0)),
        ], $this->txt('pr_keep_on'), $this->txt('pr_keep_on_info'));
        return $this->form(['keep' => $settings->keepOn() ? $keep : $keep->withValue(null)]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $settings = new PromoRiskSettings();
        $settings->save($data['keep'] !== null, (int) ($data['keep']['days'] ?? $settings->keepDays()));
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
