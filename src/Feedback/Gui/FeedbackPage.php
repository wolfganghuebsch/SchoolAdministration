<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\FeedbackRepository;
use SchoolAdministration\Feedback\PageContext;

/**
 * The page behind "Idee oder Problem?" (user decision 2026-12-26): kind and
 * message, below it the own messages with their state and answer. Name,
 * page and version go along, the class never does.
 */
final class FeedbackPage
{
    public const CMD_SHOW = 'showFeedback';
    public const CMD_SEND = 'sendFeedback';

    private \ILIAS\DI\Container $dic;

    public function __construct(private readonly \ilObjSchoolAdministrationGUI $gui, private readonly \ilSchoolAdministrationPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
    }

    public function execute(string $cmd): string
    {
        $ctrl = $this->dic->ctrl();
        if (!FeedbackButton::mayUse($this->gui->getModuleRefId(), $this->gui->getModuleObjId(), (int) $this->dic->user()->getId())) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $ctrl->redirect($this->gui, 'showContent');
        }
        FeedbackButton::addCss($this->plugin);
        $back = PageContext::back($this->query(PageContext::PARAM_BACK));
        $tabs = $this->dic->tabs();
        $tabs->clearTargets();
        $tabs->setBackTarget($this->dic->language()->txt('back'), $back !== '' ? $back : $ctrl->getLinkTarget($this->gui, $this->gui->getStandardCmd()));
        // kept for the form and the page after sending
        $ctrl->setParameter($this->gui, PageContext::PARAM_PAGE, rawurlencode($this->page()));
        $ctrl->setParameter($this->gui, PageContext::PARAM_BACK, rawurlencode($back));
        return '<div class="xsa-fb xsa-fb-write">' . ($cmd === self::CMD_SEND ? $this->send() : $this->show($this->form())) . '</div>';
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

    private function form(): StandardForm
    {
        $field = $this->dic->ui()->factory()->input()->field();
        $kind = $field->radio($this->plugin->txt('fb_kind'))->withRequired(true);
        foreach (Feedback::KINDS as $k) {
            $kind = $kind->withOption($k, $this->plugin->txt('fb_kind_' . $k), $this->plugin->txt('fb_kind_' . $k . '_info'));
        }
        $version = (string) $this->plugin->getVersion();
        $along = $this->page() !== ''
            ? sprintf($this->plugin->txt('fb_along'), $this->page(), $version)
            : sprintf($this->plugin->txt('fb_along_no_page'), $version);
        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this->gui, self::CMD_SEND),
            ['feedback' => $field->section([
                'kind' => $kind->withValue(Feedback::KINDS[0]),
                'message' => $field->textarea($this->plugin->txt('fb_message'), $this->plugin->txt('fb_no_names'))
                    ->withRequired(true)
                    ->withMaxLimit(Feedback::MAX_LENGTH)
                    ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                        // only blanks are no message
                        static fn(mixed $v): bool => trim((string) $v) !== '',
                        $this->plugin->txt('fb_message_empty')
                    )),
            ], $this->plugin->txt('fb_title'), $along)]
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
        (new FeedbackRepository($this->dic->database()))->add(
            (int) $this->dic->user()->getId(),
            (string) $data['feedback']['kind'],
            $this->page(),
            (string) $this->plugin->getVersion(),
            trim((string) $data['feedback']['message'])
        );
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->plugin->txt('fb_sent'), true);
        $this->dic->ctrl()->redirect($this->gui, self::CMD_SHOW);
    }
}
