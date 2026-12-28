<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Cron\ClassBookBackupJob;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Sicherung: the monthly mail to the class teachers and its texts. */
final class BackupTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbbackup';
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
        return Intro::html($this->plugin, 'cb_cfg_backup_info') . $this->render($form)
            . ((new ClassBookSettings())->backupOn() ? $this->cronStatus(ClassBookBackupJob::ID, $this->txt('cron_cb_backup')) : '');
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new ClassBookSettings();
        $field = $this->ui->input()->field();
        $inputs = [
            'subject' => $field->text($this->txt('cb_backup_subject'))->withMaxLength(500),
            'body' => $field->textarea($this->txt('cb_backup_body'), $this->txt('cb_backup_body_info')),
            'big' => $field->textarea($this->txt('cb_backup_big'), $this->txt('cb_backup_big_info')),
        ];
        foreach ($inputs as $part => $input) {
            $inputs[$part] = $input->withValue($settings->backupText($part, $this->plugin));
        }
        $backup = $field->optionalGroup($inputs, $this->txt('cb_backup_on'));
        return $this->form(['backup' => $settings->backupOn() ? $backup : $backup->withValue(null)]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->page($form);
        }
        $settings = new ClassBookSettings();
        $settings->saveBackupOn($data['backup'] !== null);
        if ($data['backup'] !== null) {
            $settings->saveBackupTexts(array_map('strval', $data['backup']), $this->plugin);
        }
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
