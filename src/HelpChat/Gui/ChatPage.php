<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat\Gui;

use SchoolAdministration\Feedback\Gui\FeedbackMetaBar;
use SchoolAdministration\Help\Gui\HelpPage;
use SchoolAdministration\Help\HelpBook;
use SchoolAdministration\HelpChat\ChatPrompt;
use SchoolAdministration\HelpChat\HelpChat;
use SchoolAdministration\HelpChat\OnlineHelp;
use SchoolAdministration\HelpChat\Passage;

/**
 * "Frage stellen" behind the button on top of ILIAS: the chat with the help.
 * The conversation is kept only in the page in the browser and is gone when
 * it is left; the answers come as JSON (js/help_chat.js).
 */
final class ChatPage
{
    public const CMD_SHOW = 'showChat';
    public const CMD_ASK = 'askChat';
    public const CMD_WISH = 'chatWish';
    public const CMD_HELP = 'showHelp';
    /** POST: the question, for the answer and for "Als Wunsch melden" */
    public const QUESTION = 'xsa_hc_question';
    private const HISTORY = 'xsa_hc_history';

    private \ILIAS\DI\Container $dic;

    public function __construct(private readonly \ilSchoolAdministrationFeedbackGUI $gui, private readonly \ilSchoolAdministrationPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
    }

    public function show(): string
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/help_chat.css');
        $tpl->addJavaScript($this->plugin->getDirectory() . '/js/help_chat.js');
        $ctrl = $this->dic->ctrl();
        $texts = [
            'you' => $this->plugin->txt('hc_you'),
            'answer' => $this->plugin->txt('hc_answer'),
            'wait' => $this->plugin->txt('hc_wait'),
            'failed' => $this->plugin->txt('hc_err_failed'),
            'read' => $this->plugin->txt('hc_read'),
            'wish' => $this->plugin->txt('hc_wish'),
        ];
        $wish = FeedbackMetaBar::isOn()
            ? '<form class="xsa-hc-wish" method="post" action="' . $this->e($ctrl->getFormAction($this->gui, self::CMD_WISH)) . '" hidden><input type="hidden" name="' . self::QUESTION . '"></form>'
            : '';
        $userId = (int) $this->dic->user()->getId();
        $info = $this->plugin->txt(match (true) {
            !HelpChat::isStaff($userId) => 'hc_info_students',
            HelpChat::manuals($userId) !== [] => 'hc_info',
            default => 'hc_info_plugin',
        });
        return '<div class="xsa-hc" data-url="' . $this->e($ctrl->getFormAction($this->gui, self::CMD_ASK)) . '" data-texts="' . $this->e((string) json_encode($texts, JSON_UNESCAPED_UNICODE)) . '">'
            . '<p class="xsa-hc-info">' . $this->e($info) . '</p>'
            . '<div class="xsa-hc-list" role="log" aria-live="polite" aria-label="' . $this->e($this->plugin->txt('hc_tab')) . '"></div>'
            . '<form class="xsa-hc-ask"><textarea class="form-control" rows="2" maxlength="' . ChatPrompt::MAX_QUESTION . '" required aria-describedby="xsa_hc_note" aria-label="' . $this->e($this->plugin->txt('hc_question')) . '" placeholder="' . $this->e($this->plugin->txt('hc_question')) . '"></textarea>'
            . '<button type="submit" class="btn btn-default btn-primary">' . $this->e($this->plugin->txt('hc_ask')) . '</button></form>'
            . '<p class="xsa-hc-note" id="xsa_hc_note">' . $this->e($this->plugin->txt('hc_note')) . '</p>' . $wish
            . '<noscript><p>' . $this->e($this->plugin->txt('hc_noscript')) . '</p></noscript></div>';
    }

    /** @param string $page names of the page the person comes from */
    public function ask(string $page): never
    {
        $question = $this->question();
        $history = ChatPrompt::history(json_decode($this->post(self::HISTORY), true));
        if ($question === '') {
            $this->send(['error' => $this->plugin->txt('hc_err_empty')]);
        }
        $links = fn(string $book, string $topic, string $section): string => $this->helpLink($book, $topic, $section);
        // the answer takes a while: other pages of this person must not wait for it, nor lose what they keep in the session
        session_write_close();
        $answer = (new HelpChat($this->dic->database(), $this->plugin))->ask((int) $this->dic->user()->getId(), $question, $history, $page, $links);
        if ($answer['error'] !== '') {
            $this->send(['error' => $this->plugin->txt('hc_err_' . $answer['error'])]);
        }
        $this->send([
            'text' => $answer['text'],
            'html' => ChatPrompt::html($answer['text']),
            'links' => array_map($this->link(...), $answer['passages']),
            'wish' => !$answer['known'],
        ]);
    }

    /** @return array{title: string, url: string, page: int} page: opens in the help of ILIAS; neither: only named */
    private function link(Passage $passage): array
    {
        $isIlias = str_starts_with($passage->url, OnlineHelp::LINK);
        return [
            'title' => $passage->label(),
            'url' => $isIlias ? '' : $passage->url,
            'page' => $isIlias && OnlineHelp::isShown() ? (int) substr($passage->url, strlen(OnlineHelp::LINK)) : 0,
        ];
    }

    public function help(string $back): string
    {
        return (new HelpPage($this->gui, self::CMD_HELP, $this->plugin, HelpChat::isAdmin((int) $this->dic->user()->getId())))->render($back);
    }

    /** The question sent by the page. */
    public function question(): string
    {
        return mb_substr(trim(mb_scrub($this->post(self::QUESTION))), 0, ChatPrompt::MAX_QUESTION);
    }

    private function helpLink(string $book, string $topic, string $section): string
    {
        $ctrl = $this->dic->ctrl();
        $ctrl->setParameter($this->gui, HelpPage::PARAM_BOOK, $book === HelpBook::SCENARIOS ? $book : null);
        $ctrl->setParameter($this->gui, HelpPage::PARAM_TOPIC, $topic);
        $link = $ctrl->getLinkTarget($this->gui, self::CMD_HELP, $section);
        $ctrl->setParameter($this->gui, HelpPage::PARAM_BOOK, null);
        $ctrl->setParameter($this->gui, HelpPage::PARAM_TOPIC, null);
        return $link;
    }

    private function post(string $name): string
    {
        $post = $this->dic->http()->request()->getParsedBody();
        return is_array($post) && is_string($post[$name] ?? null) ? $post[$name] : '';
    }

    /** @param array<string, mixed> $data */
    private function send(array $data): never
    {
        $this->dic->http()->saveResponse($this->dic->http()->response()
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody(\ILIAS\Filesystem\Stream\Streams::ofString((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))));
        $this->dic->http()->sendResponse();
        $this->dic->http()->close();
    }

    private function e(string $value): string
    {
        // ILIAS templates drop "{Word}" from a text
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
