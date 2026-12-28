<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

use ILIAS\GlobalScreen\Scope\MainMenu\Provider\AbstractStaticMainMenuPluginProvider;
use ILIAS\GlobalScreen\Scope\MainMenu\Provider\StandardTopItemsProvider;
use ILIAS\UI\Component\Symbol\Icon\Standard;
use SchoolAdministration\Modules\Submissions\Data\OpenItems;

/**
 * "Klassengeschäfte (n)" in the ILIAS main bar, under "Persönlicher
 * Arbeitsraum" next to the core "Aufgaben" (user decision 2026-12-17):
 * only shown to students with open class matters.
 */
final class ClassMattersMainBar extends AbstractStaticMainMenuPluginProvider
{
    public function getStaticTopItems(): array
    {
        return [];
    }

    public function getStaticSubItems(): array
    {
        $dic = $this->dic;
        $count = static function () use ($dic): int {
            try {
                return count(OpenItems::forUser($dic->database(), (int) $dic->user()->getId()));
            } catch (\Throwable) {
                return 0;
            }
        };
        $title = $this->plugin->txt('cm_mainbar');
        $n = $count();
        try {
            $action = $dic->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, \ilSchoolAdministrationClassMattersGUI::class], 'show');
        } catch (\Throwable) {
            return [];
        }
        return [
            $this->mainmenu->link($this->if->identifier('xsa_class_matters'))
                ->withTitle($n > 0 ? sprintf('%s (%d)', $title, $n) : $title)
                ->withPosition(41)
                ->withSymbol($dic->ui()->factory()->symbol()->icon()->standard(Standard::TASK, $title))
                ->withAction($action)
                ->withParent(StandardTopItemsProvider::getInstance()->getPersonalWorkspaceIdentification())
                ->withVisibilityCallable(static fn(): bool => $count() > 0),
        ];
    }
}
