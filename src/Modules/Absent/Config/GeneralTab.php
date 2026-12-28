<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\UI\Intro;

/**
 * Modules › Absentismus › General: timetable program, reminders (cron) and
 * their intervals, retention periods.
 */
final class GeneralTab extends ConfigTab
{
    public function getId(): string
    {
        return 'absgeneral';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : Intro::html($this->plugin, 'abs_cfg_general_info') . $this->render($this->buildForm());
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new AbsentSettings();
        $field = $this->ui->input()->field();
        $days = fn(string $label, string $info, int $value) => $field->numeric($this->txt($label), $this->txt($info))
            ->withRequired(true)->withValue($value)
            ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThan(0));
        return $this->form([
            'reminders' => $field->section([
                'cron' => $field->checkbox($this->txt('abs_cron'), $this->txt('abs_cron_info'))->withValue($settings->cronOn()),
                'draft' => $days('abs_draft_days', 'abs_draft_days_info', $settings->draftDays()),
                'next' => $days('abs_next_days', 'abs_next_days_info', $settings->nextDays()),
            ], $this->txt('abs_cfg_reminders')),
            'retention' => $field->section([
                'on' => $field->checkbox($this->txt('abs_keep_on'), $this->txt('abs_keep_on_info'))->withValue($settings->keepOn()),
                'case' => $days('abs_keep_case_days', 'abs_keep_case_days_info', $settings->keepCaseDays()),
                'class' => $days('abs_keep_class_days', 'abs_keep_class_days_info', $settings->keepClassDays()),
            ], $this->txt('abs_cfg_retention')),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        (new AbsentSettings())->saveGeneral(
            (bool) ($data['reminders']['cron'] ?? false),
            (int) ($data['reminders']['draft'] ?? 7),
            (int) ($data['reminders']['next'] ?? 21),
            (int) ($data['retention']['case'] ?? 365),
            (int) ($data['retention']['class'] ?? 730),
            (bool) ($data['retention']['on'] ?? false)
        );
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
