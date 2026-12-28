<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Aufbewahrung (switchable like every automatic deletion). */
final class KeepTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbkeep';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : Intro::html($this->plugin, 'cb_cfg_keep_info') . $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new ClassBookSettings();
        $field = $this->ui->input()->field();
        $keep = $field->optionalGroup([
            'days' => $field->numeric($this->txt('cb_keep_days'), $this->txt('cb_keep_days_info'))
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
        $settings = new ClassBookSettings();
        $settings->saveKeep($data['keep'] !== null, (int) ($data['keep']['days'] ?? $settings->keepDays()));
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
