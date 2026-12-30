<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

use ILIAS\GlobalScreen\Provider\PluginProviderCollection;
use ILIAS\GlobalScreen\Scope\MainMenu\Provider\AbstractStaticMainMenuPluginProvider;
use ILIAS\GlobalScreen\Scope\MetaBar\Provider\AbstractStaticMetaBarPluginProvider;
use SchoolAdministration\Feedback\Gui\FeedbackMetaBar;

/**
 * Makes the providers of the main bar and the bar on top only when ILIAS asks for it: the plugin
 * itself is made while ILIAS starts, before there is a user and a global
 * screen, and is then kept for the whole request.
 */
final class MainBarProviders extends PluginProviderCollection
{
    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getMainBarProvider(): ?AbstractStaticMainMenuPluginProvider
    {
        global $DIC;
        if (parent::getMainBarProvider() === null && isset($DIC['global_screen'], $DIC['ilUser'])) {
            $this->setMainBarProvider(new TodoMainBar($DIC, $this->plugin));
        }
        return parent::getMainBarProvider();
    }

    public function getMetaBarProvider(): ?AbstractStaticMetaBarPluginProvider
    {
        global $DIC;
        if (parent::getMetaBarProvider() === null && isset($DIC['global_screen'], $DIC['ilUser'])) {
            $this->setMetaBarProvider(new FeedbackMetaBar($DIC, $this->plugin));
        }
        return parent::getMetaBarProvider();
    }
}
