<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\PluginName;
use SchoolAdministration\Config\Settings;

/** Sub tab "General › Name": how the plugin is called for everybody (user decision 2026-12-26). */
final class NameTab extends ConfigTab
{
    public function getId(): string
    {
        return 'name';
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
        $settings = new Settings();
        $fields = [];
        foreach (PluginName::DEFAULTS as $lang => $default) {
            $fields[$lang] = $this->field($lang, $default, $settings->get(PluginName::setting($lang)));
        }
        return $this->form($fields);
    }

    private function field(string $lang, string $default, string $value): \ILIAS\UI\Component\Input\Field\Text
    {
        return $this->ui->input()->field()
            ->text($this->txt('cfg_name_' . $lang), sprintf($this->txt('cfg_name_' . $lang . '_info'), $default, PluginName::EXPLANATIONS[$lang]))
            ->withMaxLength(PluginName::MAX_LENGTH)
            ->withValue($value)
            ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                static fn($name): bool => trim((string) $name) === '' || PluginName::isValid(trim((string) $name)),
                $this->txt('cfg_name_invalid')
            ));
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        PluginName::save(new Settings(), $this->dic->database(), array_map(static fn($name): string => trim((string) $name), $data));
        $this->success('cfg_name_saved');
        $this->redirect('show');
    }
}
