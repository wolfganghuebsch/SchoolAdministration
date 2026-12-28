<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ConfigCheck;
use SchoolAdministration\UI\Intro;

/**
 * System › "Konfiguration prüfen" (user decision 2026-12-17): what is
 * missing, hints and tips, each with a button to the place to fix it.
 */
final class CheckTab extends ConfigTab
{
    public function getId(): string
    {
        return 'check';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        $findings = (new ConfigCheck($this->dic->database(), $this->plugin))->run();
        $html = Intro::html($this->plugin, 'chk_info');
        $count = [ConfigCheck::MISSING => 0, ConfigCheck::HINT => 0, ConfigCheck::TIP => 0];
        foreach ($findings as $f) {
            $count[$f['level']]++;
        }
        if ($findings === []) {
            return $html . $this->render($this->ui->messageBox()->success($this->txt('chk_all_good')));
        }
        $summary = sprintf($this->txt('chk_summary'), $count[ConfigCheck::MISSING], $count[ConfigCheck::HINT], $count[ConfigCheck::TIP]);
        $html .= $this->render($count[ConfigCheck::MISSING] > 0 ? $this->ui->messageBox()->failure($summary) : $this->ui->messageBox()->info($summary));
        foreach ([ConfigCheck::MISSING, ConfigCheck::HINT, ConfigCheck::TIP] as $level) {
            $rows = array_values(array_filter($findings, static fn(array $f): bool => $f['level'] === $level));
            if ($rows !== []) {
                $html .= '<h3>' . $this->e($this->txt('chk_level_' . $level)) . ' (' . $count[$level] . ')</h3>'
                    . SetupBox::rows($this->gui, $this->plugin, $rows);
            }
        }
        return $html;
    }
}
