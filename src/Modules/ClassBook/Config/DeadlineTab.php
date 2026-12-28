<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Cron\ClassBookDeadlineJob;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Frist: when an open absence becomes unexcused, and who is told by mail. */
final class DeadlineTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbdue';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return $action === 'save' ? $this->save() : $this->page($this->buildForm());
    }

    private function page(\ILIAS\UI\Component\Input\Container\Form\Standard $form): string
    {
        return Intro::html($this->plugin, 'cb_cfg_due_info') . $this->render($form)
            . ((new ClassBookSettings())->dueDays() > 0 ? $this->cronStatus(ClassBookDeadlineJob::ID, $this->txt('cron_cb_deadline')) : '');
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new ClassBookSettings();
        $field = $this->ui->input()->field();
        $inputs = [
            'days' => $field->numeric($this->txt('cb_due_days'), $this->txt('cb_due_days_info'))
                ->withRequired(true)->withValue($settings->dueDays() ?: ClassBookSettings::DUE_DAYS)
                ->withAdditionalTransformation($this->dic->refinery()->int()->isGreaterThan(0)),
        ];
        foreach (ClassBookSettings::DUE_MAIL_TO as $who) {
            $inputs[$who] = $field->checkbox($this->txt('cb_due_mail_' . $who), $this->txt('cb_due_mail_' . $who . '_info'))
                ->withValue($settings->dueMailTo($who));
        }
        foreach (ClassBookSettings::DUE_TEXTS as $part) {
            $input = str_ends_with($part, '_subject')
                ? $field->text($this->txt('cb_due_' . $part))->withMaxLength(500)
                : $field->textarea($this->txt('cb_due_' . $part), $this->txt('cb_due_body_info'));
            $inputs[$part] = $input->withValue($settings->dueText($part, $this->plugin));
        }
        $due = $field->optionalGroup($inputs, $this->txt('cb_due_on'));
        return $this->form(['due' => $settings->dueDays() > 0 ? $due : $due->withValue(null)]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->page($form);
        }
        $settings = new ClassBookSettings();
        $settings->saveDueDays((int) ($data['due']['days'] ?? 0));
        if ($data['due'] !== null) {
            $settings->saveDueMail(array_map('boolval', $data['due']), array_map('strval', $data['due']), $this->plugin);
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
