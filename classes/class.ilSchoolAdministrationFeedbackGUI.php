<?php

declare(strict_types=1);

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\FeedbackRepository;
use SchoolAdministration\Feedback\Gui\FeedbackMetaBar;
use SchoolAdministration\Feedback\Gui\FeedbackPage;
use SchoolAdministration\Feedback\Notice;
use SchoolAdministration\HelpChat\Gui\ChatPage;
use SchoolAdministration\HelpChat\HelpChat;
use SchoolAdministration\UI\FormToken;

/**
 * "Feedback", opened from the bar on top of every page of ILIAS (user
 * messages 2026-12-29). For everybody who is logged in; everybody sees only
 * the own messages. Who may use the help chat has it as the first tab.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationFeedbackGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationFeedbackGUI implements ilCtrlSecurityInterface
{
    /** What is stored or sent: ILIAS then only takes it with its token. */
    public function getUnsafeGetCommands(): array
    {
        return [FeedbackPage::CMD_SEND, ChatPage::CMD_ASK];
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    public function executeCommand(): void
    {
        global $DIC;
        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $userId = (int) $DIC->user()->getId();
        if ($userId === 0 || $userId === ANONYMOUS_USER_ID) {
            $DIC->ctrl()->redirectToURL('login.php');
        }
        // who is told about new messages: from the mail and the tab to the list
        $inbox = Notice::isRecipient($userId) ? ConfigLink::to('feedback_show') : null;
        if ($inbox !== null && $DIC->ctrl()->getCmd() === Notice::CMD_INBOX) {
            $DIC->ctrl()->redirectToURL($inbox);
        }
        // the help chat and the messages are switched on and off apart from each other
        $mayAsk = HelpChat::mayAsk($userId);
        $mayWrite = FeedbackMetaBar::mayUse($userId);
        if (!$mayAsk && !$mayWrite) {
            $DIC->ctrl()->redirectToURL('ilias.php?baseClass=ilDashboardGUI');
        }
        $cmd = (string) $DIC->ctrl()->getCmd(FeedbackPage::CMD_SHOW);
        FormToken::check($this, FeedbackPage::CMD_SHOW, $plugin);
        $feedback = new FeedbackPage($this, $plugin);
        $chat = new ChatPage($this, $plugin);
        $asks = $mayAsk && (!$mayWrite || in_array($cmd, [ChatPage::CMD_SHOW, ChatPage::CMD_ASK, ChatPage::CMD_HELP], true));
        if ($asks && $cmd === ChatPage::CMD_ASK) {
            $chat->ask($feedback->prepare());
        }
        $tpl = $DIC->ui()->mainTemplate();
        $tpl->loadStandardTemplate();
        $tpl->setTitle($plugin->txt($asks ? 'hc_title' : 'fb_title'));
        if ($asks && $cmd === ChatPage::CMD_HELP) {
            $feedback->prepare();
            $tpl->setContent($chat->help($DIC->ctrl()->getLinkTarget($this, ChatPage::CMD_SHOW)));
            $tpl->printToStdout();
            return;
        }
        if ($asks) {
            $feedback->prepare();
            $content = $chat->show();
        } elseif ($cmd === ChatPage::CMD_WISH) {
            $content = $feedback->execute(FeedbackPage::CMD_SHOW, Feedback::KINDS[0], $chat->question());
        } else {
            $content = $feedback->execute($cmd);
        }
        if ($mayWrite && ($mayAsk || $inbox !== null)) {
            if ($mayAsk) {
                $DIC->tabs()->addTab(ChatPage::CMD_SHOW, $plugin->txt('hc_tab'), $DIC->ctrl()->getLinkTarget($this, ChatPage::CMD_SHOW));
            }
            $DIC->tabs()->addTab(FeedbackPage::CMD_SHOW, $plugin->txt('hc_tab_feedback'), $DIC->ctrl()->getLinkTarget($this, FeedbackPage::CMD_SHOW));
            if ($inbox !== null) {
                $new = (new FeedbackRepository($DIC->database()))->countNew();
                $DIC->tabs()->addTab(Notice::CMD_INBOX, $plugin->txt('fb_inbox') . ($new > 0 ? ' (' . $new . ')' : ''), $inbox);
            }
            $DIC->tabs()->activateTab($asks ? ChatPage::CMD_SHOW : FeedbackPage::CMD_SHOW);
        }
        $tpl->setContent($content);
        $tpl->printToStdout();
    }
}
