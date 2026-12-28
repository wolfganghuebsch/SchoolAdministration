<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\FeedbackMailer;
use SchoolAdministration\Feedback\FeedbackRepository;
use SchoolAdministration\Feedback\Gui\FeedbackButton;
use SchoolAdministration\Feedback\Gui\FeedbackRows;
use SchoolAdministration\Feedback\ProjectText;
use SchoolAdministration\UI\CopyText;

/**
 * "Rückmeldungen" (user decision 2026-12-26): what teachers wrote with
 * "Idee oder Problem?". Every message gets a state and an answer (ILIAS
 * mail to the person). Chosen messages can be copied as text without the
 * sender, after checking them; the plugin never sends them anywhere.
 */
final class FeedbackTab extends ConfigTab
{
    private const PARAM = 'xsa_fb_id';
    private const PARAM_VIEW = 'xsa_fb_view';
    private const VIEW_OPEN = 'open';
    private const VIEW_ALL = 'all';

    public function getId(): string
    {
        return 'feedback';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function readActions(): array
    {
        return ['show', 'open', 'copy'];
    }

    public function execute(string $action): string
    {
        FeedbackButton::addCss($this->plugin);
        $this->ctrl->setParameter($this->gui, self::PARAM_VIEW, $this->view());
        return '<div class="xsa-fb">' . match ($action) {
            'open' => $this->open(),
            'save' => $this->save(),
            'copy' => $this->copy(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        } . '</div>';
    }

    private function repo(): FeedbackRepository
    {
        return new FeedbackRepository($this->dic->database());
    }

    // ---------------------------------------------------------------------
    // List
    // ---------------------------------------------------------------------

    /** @return array<string, string> filter => label */
    private function views(): array
    {
        return [
            self::VIEW_OPEN => $this->txt('fb_view_open'),
            Feedback::PLANNED => $this->txt('fb_state_planned'),
            Feedback::DONE => $this->txt('fb_state_done'),
            Feedback::DECLINED => $this->txt('fb_state_declined'),
            self::VIEW_ALL => $this->txt('fb_view_all'),
        ];
    }

    private function view(): string
    {
        $view = $this->queryString(self::PARAM_VIEW);
        return isset($this->views()[$view]) ? $view : self::VIEW_OPEN;
    }

    private function show(): string
    {
        $links = [];
        foreach ($this->views() as $view => $label) {
            $this->ctrl->setParameter($this->gui, self::PARAM_VIEW, $view);
            $links[$label] = $this->link('show');
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_VIEW, $this->view());
        $html = '<p>' . $this->e($this->txt('fb_cfg_info')) . '</p><div class="xsa-fb-views">' . $this->render(
            $this->ui->viewControl()->mode($links, $this->txt('fb_view'))->withActive($this->views()[$this->view()])
        ) . '</div>';

        $list = $this->repo()->byState(match ($this->view()) {
            self::VIEW_OPEN => Feedback::OPEN,
            self::VIEW_ALL => [],
            default => [$this->view()],
        });
        if ($list === []) {
            return $html . $this->info($this->txt('fb_none'));
        }
        $rows = array_map(fn(Feedback $f): string => FeedbackRows::admin(
            $f,
            $this->detail($f),
            $this->txt('fb_state_' . $f->state),
            $this->render($this->ui->button()->standard($this->txt('fb_open'), $this->feedbackLink('open', $f)))
        ), $list);
        return $html . '<form method="post" action="' . $this->e($this->formAction('copy')) . '">'
            . FeedbackRows::list($rows)
            . '<p><button type="submit" class="btn btn-default btn-primary">' . $this->e($this->txt('fb_copy')) . '</button></p></form>';
    }

    private function detail(Feedback $f): string
    {
        return implode(' · ', array_filter([$this->txt('fb_kind_' . $f->kind), $this->name($f->usrId), $f->page, date('d.m.Y', $f->created)]));
    }

    private function name(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
        return $name !== '' ? $name : $this->txt('fb_unknown_person');
    }

    private function feedbackLink(string $action, Feedback $f): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM, $f->id);
        $link = $this->link($action);
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $link;
    }

    private function backToList(): void
    {
        $this->dic->tabs()->clearTargets();
        $this->dic->tabs()->setBackTarget($this->txt('cfg_group_feedback'), $this->link('show'));
    }

    // ---------------------------------------------------------------------
    // One message
    // ---------------------------------------------------------------------

    private function requested(): Feedback
    {
        $feedback = $this->repo()->get($this->queryInt(self::PARAM));
        if ($feedback === null) {
            $this->redirect('show');
        }
        return $feedback;
    }

    private function open(): string
    {
        $f = $this->requested();
        if ($f->state === Feedback::NEW && \ilSchoolAdministrationConfigGUI::mayWrite()) {
            $this->repo()->update($f->id, Feedback::READ, $f->answer);
            $f = $this->requested();
        }
        return $this->page($f, $this->answerForm($f));
    }

    private function page(Feedback $f, StandardForm $form): string
    {
        $this->backToList();
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->lng('delete'), $this->feedbackLink('confirmDelete', $f)));
        $version = $f->version !== '' ? ' · ' . sprintf($this->txt('fb_version'), $f->version) : '';
        return $this->render($this->ui->panel()->standard(
            $this->detail($f) . $version,
            $this->ui->legacy('<p class="xsa-fb-message">' . nl2br(FeedbackRows::e($f->message), false) . '</p>')
        )) . $this->render($form);
    }

    private function answerForm(Feedback $f): StandardForm
    {
        $states = [];
        foreach (Feedback::STATES as $state) {
            // once opened a message is no longer new
            if ($state !== Feedback::NEW) {
                $states[$state] = $this->txt('fb_state_' . $state);
            }
        }
        $field = $this->ui->input()->field();
        $this->ctrl->setParameter($this->gui, self::PARAM, $f->id);
        $form = $this->form([
            'reply' => $field->section([
                'state' => $field->select($this->txt('fb_state'), $states)
                    ->withRequired(true)
                    ->withValue($f->state === Feedback::NEW ? Feedback::READ : $f->state),
                'answer' => $field->textarea($this->txt('fb_answer'), $this->txt('fb_answer_info'))
                    ->withMaxLimit(Feedback::MAX_LENGTH)
                    ->withValue($f->answer),
            ], $this->txt('fb_reply')),
        ]);
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $form;
    }

    private function save(): string
    {
        $f = $this->requested();
        $form = $this->answerForm($f);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->page($f, $form);
        }
        $answer = trim((string) ($data['reply']['answer'] ?? ''));
        $this->repo()->update($f->id, (string) $data['reply']['state'], $answer);
        // only a new or changed answer is mailed, a new state alone is not
        if ($answer === '' || $answer === $f->answer) {
            $this->success('cfg_saved');
        } elseif ((new FeedbackMailer($this->dic->database(), $this->plugin))->answer($this->requested(), (int) $this->dic->user()->getId())) {
            $this->success('fb_answered');
        } else {
            $this->failure($this->txt('fb_answer_not_sent'), true);
        }
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $f = $this->requested();
        $this->backToList();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->feedbackAction($f));
        $confirm->setHeaderText($this->txt('fb_delete_confirm'));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        $confirm->addItem('id', (string) $f->id, $this->e($f->title()));
        return $confirm->getHTML();
    }

    private function feedbackAction(Feedback $f): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM, $f->id);
        $action = $this->ctrl->getFormAction($this->gui);
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $action;
    }

    private function delete(): string
    {
        $this->repo()->delete($this->requested()->id);
        $this->success('fb_deleted');
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // Copy as text
    // ---------------------------------------------------------------------

    private function copy(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $kindly = $this->dic->refinery()->kindlyTo();
        $ids = $post->has(FeedbackRows::POST_IDS) ? $post->retrieve(FeedbackRows::POST_IDS, $kindly->listOf($kindly->int())) : [];
        $list = array_values(array_filter($this->repo()->byState(), static fn(Feedback $f): bool => in_array($f->id, $ids, true)));
        if ($list === []) {
            $this->failure($this->txt('fb_copy_none'), true);
            $this->redirect('show');
        }
        $this->backToList();
        $kinds = [];
        foreach (Feedback::KINDS as $kind) {
            $kinds[$kind] = $this->txt('fb_kind_' . $kind);
        }
        return $this->info($this->txt('fb_copy_check')) . CopyText::html(
            'xsa_fb_text',
            ProjectText::build($list, $kinds, $this->txt('fb_version')),
            $this->txt('fb_copy_do'),
            $this->txt('fb_copied'),
            $this->txt('fb_copy_text'),
            true
        );
    }
}
