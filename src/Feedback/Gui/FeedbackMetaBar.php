<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback\Gui;

use ILIAS\GlobalScreen\Scope\MetaBar\Provider\AbstractStaticMetaBarPluginProvider;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Feedback\FeedbackRepository;
use SchoolAdministration\Feedback\Notice;
use SchoolAdministration\Feedback\PageSource;
use SchoolAdministration\HelpChat\Gui\ChatPage;
use SchoolAdministration\HelpChat\HelpChat;

/**
 * "Feedback" in the bar on top of ILIAS (user messages 2026-12-29): one
 * button for wishes and improvements, on every page, for everybody who is
 * logged in. Who may use the help chat finds it behind the same button.
 */
final class FeedbackMetaBar extends AbstractStaticMetaBarPluginProvider
{
    public const SETTING_OFF = 'feedback_off';

    public static function isOn(): bool
    {
        return !(new Settings())->getBool(self::SETTING_OFF);
    }

    /** The visitors of the public area have no name to answer to. */
    public static function mayUse(int $userId): bool
    {
        return $userId > 0 && $userId !== ANONYMOUS_USER_ID && self::isOn();
    }

    public function getMetaBarItems(): array
    {
        try {
            $userId = (int) $this->dic->user()->getId();
            $chat = HelpChat::mayAsk($userId);
            $feedback = self::mayUse($userId);
            if (!$chat && !$feedback) {
                return [];
            }
            $link = $this->dic->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, \ilSchoolAdministrationFeedbackGUI::class], $chat ? ChatPage::CMD_SHOW : FeedbackPage::CMD_SHOW)
                . '&' . http_build_query(PageSource::parameters(), '', '&', PHP_QUERY_RFC3986);
            // the word beside the symbol: ILIAS only shows the symbol, which looks like its chat
            $this->globalScreen()->layout()->meta()->addCss($this->plugin->getDirectory() . '/templates/css/metabar.css');
            $symbol = $this->dic->ui()->factory()->symbol()->glyph()->comment();
            $new = $feedback && Notice::isRecipient($userId) ? (new FeedbackRepository($this->dic->database()))->countNew() : 0;
            if ($new > 0) {
                $symbol = $symbol->withCounter($this->dic->ui()->factory()->counter()->novelty($new));
            }
            return [
                $this->globalScreen()->metaBar()->topLinkItem($this->if->identifier('xsa_feedback'))
                    ->withTitle($this->plugin->txt($chat ? ($feedback ? 'hc_button_both' : 'hc_tab') : 'fb_button'))
                    ->withSymbol($symbol)
                    ->withAction($link)
                    // after the help, before the search
                    ->withPosition(1),
            ];
        } catch (\Throwable) {
            // a button never breaks a page of ILIAS
            return [];
        }
    }
}
