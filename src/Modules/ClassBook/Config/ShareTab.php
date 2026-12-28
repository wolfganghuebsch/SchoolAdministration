<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Share\ClassShare;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Für die Klasse: what closing an hour writes into the ILIAS group, and whether students see their own absences. */
final class ShareTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbshare';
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
        $off = (new ClassBookSettings())->shareNews() && !ClassShare::newsInIlias();
        return Intro::html($this->plugin, 'cb_cfg_share_info')
            . ($off ? $this->render($this->ui->messageBox()->info($this->txt('cb_share_news_ilias_off'))) : '') . $this->render($form);
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $settings = new ClassBookSettings();
        $field = $this->ui->input()->field();
        return $this->form([
            'news' => $field->checkbox($this->txt('cb_share_news'), $this->txt('cb_share_news_info'))->withValue($settings->shareNews()),
            'tasks' => $field->checkbox($this->txt('cb_share_tasks'), $this->txt('cb_share_tasks_info'))->withValue($settings->shareTasks()),
            'own' => $field->checkbox($this->txt('cb_own_title'), $this->txt('cb_own_switch_info'))->withValue($settings->showOwn()),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->page($form);
        }
        (new ClassBookSettings())->saveShare((bool) $data['news'], (bool) $data['tasks'], (bool) $data['own']);
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
