<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Zeichen: what stands on the buttons and in the files for "present", "absent" … */
final class SymbolsTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbsymbols';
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
        return Intro::html($this->plugin, 'cb_cfg_symbols_info') . $this->render($form);
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $symbols = (new ClassBookSettings())->symbols();
        $inputs = [];
        foreach (Marks::ALL as $code) {
            $inputs[$code] = $this->ui->input()->field()->text($this->txt('cb_mark_' . strtolower($code)), sprintf($this->txt('cb_symbol_usual'), $code))
                ->withMaxLength(Marks::SYMBOL_LENGTH)->withValue($symbols[$code] ?? $code);
        }
        return $this->form($inputs);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->page($form);
        }
        $symbols = Marks::cleanSymbols(array_map(strval(...), $data));
        if ($symbols === null) {
            $this->failure($this->txt('cb_symbol_twice'));
            return $this->page($form);
        }
        (new ClassBookSettings())->saveSymbols($symbols);
        $this->success('cfg_saved');
        $this->redirect('show');
    }
}
