<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\FeedbackRepository;
use SchoolAdministration\Feedback\PageContext;
use SchoolAdministration\Feedback\PageSource;

/**
 * The page behind "Feedback" (user messages 2026-12-26 and 2026-12-29): kind
 * and message, below it the own messages with their state and answer. Name,
 * kind of page and version go along, a title (class, course) never does.
 */
final class FeedbackPage
{
    public const CMD_SHOW = 'showFeedback';
    public const CMD_SEND = 'sendFeedback';

    private \ILIAS\DI\Container $dic;

    public function __construct(private readonly \ilSchoolAdministrationFeedbackGUI $gui, private readonly \ilSchoolAdministrationPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
    }

    /** @param string $kind and $message: what the empty form starts with */
    public function execute(string $cmd, string $kind = Feedback::KINDS[0], string $message = ''): string
    {
        $this->prepare();
        self::addCss($this->plugin);
        return '<div class="xsa-fb xsa-fb-write">' . ($cmd === self::CMD_SEND ? $this->send() : $this->show($this->form($kind, $message))) . '</div>';
    }

    /**
     * The way back and what goes along in every link; also for the chat
     * beside this page.
     *
     * @return string name of the page the person comes from
     */
    public function prepare(): string
    {
        $ctrl = $this->dic->ctrl();
        $back = PageContext::back($this->query(PageContext::PARAM_BACK));
        $tabs = $this->dic->tabs();
        $tabs->clearTargets();
        $tabs->setBackTarget($this->dic->language()->txt('back'), $back !== '' ? $back : 'ilias.php?baseClass=ilDashboardGUI');
        // the button on top of this page leads here again, not to a message about this page
        PageSource::set($this->area(), $this->page(), $back);
        // kept for the form and the page after sending
        $ctrl->setParameter($this->gui, PageContext::PARAM_AREA, $this->area());
        $ctrl->setParameter($this->gui, PageContext::PARAM_PAGE, rawurlencode($this->page()));
        $ctrl->setParameter($this->gui, PageContext::PARAM_BACK, rawurlencode($back));
        return $this->page();
    }

    public static function addCss(\ilSchoolAdministrationPlugin $plugin): void
    {
        global $DIC;
        $DIC->ui()->mainTemplate()->addCss($plugin->getDirectory() . '/templates/css/feedback.css');
    }

    private function query(string $name): string
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : '';
    }

    private function page(): string
    {
        return PageContext::page($this->query(PageContext::PARAM_PAGE));
    }

    private function area(): string
    {
        return $this->query(PageContext::PARAM_AREA) === Feedback::PLUGIN ? Feedback::PLUGIN : Feedback::ILIAS;
    }

    /** Of what the message is about. */
    private function version(): string
    {
        return $this->area() === Feedback::PLUGIN ? (string) $this->plugin->getVersion() : ILIAS_VERSION_NUMERIC;
    }

    private function form(string $start = Feedback::KINDS[0], string $message = ''): StandardForm
    {
        $field = $this->dic->ui()->factory()->input()->field();
        $kind = $field->radio($this->plugin->txt('fb_kind'))->withRequired(true);
        foreach (Feedback::KINDS as $k) {
            $kind = $kind->withOption($k, $this->plugin->txt('fb_kind_' . $k), $this->plugin->txt('fb_kind_' . $k . '_info'));
        }
        $along = $this->page() !== '' ? sprintf($this->plugin->txt('fb_along'), $this->page()) : $this->plugin->txt('fb_along_no_page');
        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this->gui, self::CMD_SEND),
            ['feedback' => $field->section([
                'kind' => $kind->withValue(in_array($start, Feedback::KINDS, true) ? $start : Feedback::KINDS[0]),
                'message' => $field->textarea($this->plugin->txt('fb_message'), $this->plugin->txt('fb_no_names'))
                    ->withValue(mb_substr($message, 0, Feedback::MAX_LENGTH))
                    ->withRequired(true)
                    ->withMaxLimit(Feedback::MAX_LENGTH)
                    ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                        // only blanks are no message
                        static fn(mixed $v): bool => trim((string) $v) !== '',
                        $this->plugin->txt('fb_message_empty')
                    )),
            ], $this->plugin->txt('fb_section'), $along)]
        )->withSubmitLabel($this->plugin->txt('fb_send'));
    }

    private function show(StandardForm $form): string
    {
        $renderer = $this->dic->ui()->renderer();
        $html = $renderer->render($form);
        $own = (new FeedbackRepository($this->dic->database()))->byUser((int) $this->dic->user()->getId());
        if ($own === []) {
            return $html;
        }
        $rows = array_map(fn(Feedback $f): string => FeedbackRows::own(
            $f,
            sprintf($this->plugin->txt('fb_own_detail'), $this->plugin->txt('fb_kind_' . $f->kind), date('d.m.Y', $f->created)),
            // "new" is the view of the administration
            $this->plugin->txt($f->state === Feedback::NEW ? 'fb_state_sent' : 'fb_state_' . $f->state),
            $f->answer !== '' ? sprintf($this->plugin->txt('fb_answer_is'), $f->answer) : ''
        ), $own);
        return $html . $renderer->render($this->dic->ui()->factory()->panel()->standard(
            $this->plugin->txt('fb_own'),
            $this->dic->ui()->factory()->legacy(FeedbackRows::list($rows))
        ));
    }

    private function send(): string
    {
        $form = $this->form()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->show($form);
        }
        $userId = (int) $this->dic->user()->getId();
        $repo = new FeedbackRepository($this->dic->database());
        if ($repo->countSince($userId, time() - 86400) >= Feedback::MAX_PER_DAY) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->plugin->txt('fb_too_many'));
            return $this->show($form);
        }
        $repo->add(
            $userId,
            (string) $data['feedback']['kind'],
            $this->page(),
            $this->version(),
            trim((string) $data['feedback']['message']),
            $this->area()
        );
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->plugin->txt('fb_sent'), true);
        $this->dic->ctrl()->redirect($this->gui, self::CMD_SHOW);
    }
}
