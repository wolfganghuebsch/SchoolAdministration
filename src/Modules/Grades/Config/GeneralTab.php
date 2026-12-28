<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Grades\GradeSettings;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Notenabfrage › General: who is invited to a new grade query,
 * when the reminder goes out and when a query is deleted. "Noten
 * eintragen bis" is a date and the template is chosen in the query (no
 * defaults here, user decision 2026-12-16).
 * The class teacher only clicks on, but may change them in her query.
 */
final class GeneralTab extends ConfigTab
{
    public function getId(): string
    {
        return 'grdgeneral';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : Intro::html($this->plugin, 'grd_cfg_general_info') . $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new GradeSettings();
        $field = $this->ui->input()->field();
        $days = fn(string $label, int $value) => $field->numeric($this->txt($label))
            ->withRequired(true)->withValue($value)
            ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThan(0));
        $audience = $field->radio($this->txt('grd_audience'), $this->txt('grd_audience_info'))->withRequired(true);
        foreach (GradeSettings::AUDIENCES as $value) {
            $audience = $audience->withOption($value, $this->txt('grd_audience_' . $value));
        }
        $remind = $field->optionalGroup(['days' => $days('grd_remind_days', $settings->remindDays())], $this->txt('grd_cron'), $this->txt('grd_cron_info'));
        $keep = $field->optionalGroup(['days' => $days('grd_keep_days', $settings->keepDays())], $this->txt('grd_keep_on'), $this->txt('grd_keep_on_info'));
        return $this->form([
            'audience' => $audience->withValue($settings->audience()),
            'remind' => $settings->cronOn() ? $remind : $remind->withValue(null),
            'keep' => $settings->keepOn() ? $keep : $keep->withValue(null),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $settings = new GradeSettings();
        $settings->save(
            (string) ($data['audience'] ?? GradeSettings::AUDIENCE_SUBJECT),
            $data['remind'] !== null,
            (int) ($data['remind']['days'] ?? $settings->remindDays()),
            (int) ($data['keep']['days'] ?? $settings->keepDays()),
            $data['keep'] !== null
        );
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
