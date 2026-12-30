<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\School\Poll;
use SchoolAdministration\School\PollMailer;
use SchoolAdministration\School\PollRepository;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Lehrkräfte › Umfragen (user decision 2026-12-17): a question with
 * answers for the teachers of the Kollegium. Class teachers and the school
 * management create, change, remind and delete; the teachers of the
 * Kollegium chosen in the poll (all ticked at first) vote (one or several answers, a comment) until "Abstimmen
 * bis" and sees the whole result with names (not anonymous). Invitation
 * and "Jetzt erinnern" by ILIAS mail from the own account; the automatic
 * reminder and the deletion after the given period run in the daily cron
 * job (Cron\PollJob).
 */
final class PollsTab extends ConfigTab
{
    private const NS = 'xsa_poll';
    public const PARAM = 'xsa_poll_id';
    private const POST_CHOICE = 'xsa_poll_choice';
    private const POST_COMMENT = 'xsa_poll_comment';
    /** What a teacher who only votes may do. */
    public const VOTER_ACTIONS = ['show', 'view', 'vote'];

    public function getId(): string
    {
        return 'polls';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        if (!in_array($action, self::VOTER_ACTIONS, true) && !$this->mayEdit()) {
            $this->failure($this->lng('permission_denied'), true);
            $this->redirect('show');
        }
        return match ($action) {
            'view' => $this->view(),
            'vote' => $this->vote(),
            'add' => $this->pollForm(null)->getHTML(),
            'create' => $this->save(null),
            'edit' => $this->pollForm($this->requested())->getHTML(),
            'update' => $this->save($this->requested()),
            'invite' => $this->invite(),
            'remind' => $this->remind(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function repo(): PollRepository
    {
        return new PollRepository($this->dic->database());
    }

    private function objId(): int
    {
        return $this->gui->getSchoolObjId();
    }

    private function refId(): int
    {
        return $this->gui->getSchoolRefId();
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    /** Class teachers and the school management (while the Kollegium is empty: who may use the tab). */
    private function mayEdit(): bool
    {
        return SchoolAccess::mayAdminister($this->refId(), $this->userId())
            && (Staff::isLead($this->objId(), $this->refId(), $this->userId()) || !Staff::isSetUp($this->objId()));
    }

    /** @return list<int> the teachers of the Kollegium who can vote */
    private function kollegium(): array
    {
        return PollMailer::voters($this->dic->database(), $this->objId(), $this->refId());
    }

    /** @return list<int> who is asked in this poll */
    private function voters(Poll $poll): array
    {
        return $poll->participants($this->kollegium());
    }

    private function today(): string
    {
        return date('Y-m-d');
    }

    private function requested(): Poll
    {
        $id = ListTable::getRequestedId(self::NS);
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM);
        $poll = $this->repo()->get($id, $this->objId());
        if ($poll === null) {
            $this->redirect('show');
        }
        return $poll;
    }

    private function pollLink(string $action, Poll $poll): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        $link = $this->link($action);
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $link;
    }

    private function name(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
        return $name !== '' ? $name : $this->txt('poll_unknown_person');
    }

    private static function date(?string $date): string
    {
        return $date !== null ? date('d.m.Y', (int) strtotime($date)) : '–';
    }

    // ---------------------------------------------------------------------
    // List
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'poll_info');
        $edit = $this->mayEdit();
        $add = $this->ui->button()->primary($this->txt('poll_add'), $this->link('add'));
        $polls = $this->repo()->byObject($this->objId());
        if ($polls === []) {
            $box = $this->ui->messageBox()->info($this->txt('poll_none'));
            return $html . $this->render($edit ? $box->withButtons([$add]) : $box);
        }
        if ($edit) {
            $this->dic->toolbar()->addComponent($add);
        }
        $kollegium = $this->kollegium();
        $me = $this->userId();
        $today = $this->today();
        $records = [];
        foreach ($polls as $poll) {
            $voters = $poll->participants($kollegium);
            $answers = $this->repo()->answers($poll->id);
            $voted = count(array_intersect(array_keys($answers), $voters));
            $records[] = [
                'id' => (string) $poll->id,
                'data' => [
                    'question' => ListTable::text($poll->question),
                    'deadline' => ListTable::text($poll->isOpen($today) ? self::date($poll->deadline) : sprintf($this->txt('poll_closed_on'), self::date($poll->deadline))),
                    'state' => ListTable::text(sprintf($this->txt('poll_state'), $voted, count($voters))),
                    'mine' => ListTable::text(!in_array($me, $voters, true) ? '–' : $this->txt(isset($answers[$me]) ? 'poll_mine_done' : 'poll_mine_open')),
                ],
                'sort' => ['deadline' => (string) $poll->deadline],
                'disabled' => $edit ? [] : ['edit', 'delete'],
            ];
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_polls', $this->txt('mng_sub_polls'), [
            'question' => $column->text($this->txt('poll_question')),
            'deadline' => $column->text($this->txt('poll_deadline')),
            'state' => $column->text($this->txt('poll_col_state')),
            'mine' => $column->text($this->txt('poll_col_mine')),
        ], $records, 50))->withRowAction('view', $this->txt('poll_open'), $this->link('view'), self::NS);
        if ($edit) {
            $table = $table->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
                ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS);
        }
        return $html . $table->render();
    }

    // ---------------------------------------------------------------------
    // One poll: vote and result
    // ---------------------------------------------------------------------

    private function view(): string
    {
        $poll = $this->requested();
        $voters = $this->voters($poll);
        $answers = $this->repo()->answers($poll->id);
        $me = $this->userId();
        $open = $poll->isOpen($this->today());
        if ($this->mayEdit()) {
            $toolbar = $this->dic->toolbar();
            if ($poll->sent === 0) {
                $toolbar->addComponent($this->ui->button()->primary($this->txt('poll_invite'), $this->pollLink('invite', $poll)));
            } elseif ($open && PollMailer::open($voters, $answers) !== []) {
                $toolbar->addComponent($this->ui->button()->standard($this->txt('poll_remind'), $this->pollLink('remind', $poll)));
            }
            $toolbar->addComponent($this->ui->button()->standard($this->lng('edit'), $this->pollLink('edit', $poll)));
        }
        $facts = [$this->txt('poll_deadline') => self::date($poll->deadline) . ($open ? '' : ' (' . $this->txt('poll_closed') . ')')];
        $facts[$this->txt('poll_kind')] = $this->txt($poll->multi ? 'poll_multi_yes' : 'poll_multi_no');
        $html = '<h2>' . $this->e($poll->question) . '</h2>'
            . $this->render($this->ui->listing()->descriptive(array_map(fn(string $v): string => $this->e($v), $facts)));
        if ($open && in_array($me, $voters, true)) {
            $html .= $this->voteForm($poll, $answers[$me] ?? null)->getHTML();
        } elseif ($open) {
            $html .= $this->info($this->txt('poll_not_asked'));
        }
        return $html . $this->result($poll, $voters, $answers);
    }

    private function voteForm(Poll $poll, ?array $answer): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        $form->setFormAction($this->formAction('vote'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $form->setTitle($this->txt($answer === null ? 'poll_vote_title' : 'poll_vote_change_title'));
        if ($poll->multi) {
            $input = new \ilCheckboxGroupInputGUI($this->txt('poll_answers'), self::POST_CHOICE);
            foreach ($poll->options as $o) {
                $input->addOption(new \ilCheckboxOption(Html::e($o['title']), (string) $o['id']));
            }
            $input->setValue(array_map('strval', $answer['choices'] ?? []));
            $input->setInfo($this->txt('poll_multi_info'));
        } else {
            $input = new \ilRadioGroupInputGUI($this->txt('poll_answers'), self::POST_CHOICE);
            foreach ($poll->options as $o) {
                $input->addOption(new \ilRadioOption(Html::e($o['title']), (string) $o['id']));
            }
            $input->setValue((string) ($answer['choices'][0] ?? ''));
        }
        $input->setRequired(true);
        $form->addItem($input);
        $comment = new \ilTextAreaInputGUI($this->txt('poll_comment'), self::POST_COMMENT);
        $comment->setInfo($this->txt('poll_comment_info'));
        $comment->setRows(3);
        $comment->setValue($answer['comment'] ?? '');
        $form->addItem($comment);
        $form->addCommandButton($this->cmd('vote'), $this->txt($answer === null ? 'poll_vote' : 'poll_vote_change'));
        return $form;
    }

    private function vote(): string
    {
        $poll = $this->requested();
        $me = $this->userId();
        if (!$poll->isOpen($this->today()) || !in_array($me, $this->voters($poll), true)) {
            $this->failure($this->txt('poll_vote_not_possible'), true);
            $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
            $this->redirect('view');
        }
        $form = $this->voteForm($poll, $this->repo()->answers($poll->id)[$me] ?? null);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $raw = $form->getInput(self::POST_CHOICE);
        $ids = array_map(static fn(array $o): int => $o['id'], $poll->options);
        $choices = array_values(array_intersect(array_map('intval', is_array($raw) ? $raw : [$raw]), $ids));
        if (!$poll->multi) {
            $choices = array_slice($choices, 0, 1);
        }
        $this->repo()->vote($poll->id, $me, $choices, (string) $form->getInput(self::POST_COMMENT));
        $this->success('poll_voted');
        $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        $this->redirect('view');
    }

    /**
     * The result for everybody: per answer the number and the names, the
     * comments, who has not voted yet.
     *
     * @param list<int> $voters
     */
    private function result(Poll $poll, array $voters, array $answers): string
    {
        $tally = $poll->tally($answers);
        $total = count($answers);
        $rows = '';
        foreach ($poll->options as $o) {
            $who = array_map(fn(int $id): string => $this->name($id), $tally[$o['id']]);
            sort($who);
            $count = count($tally[$o['id']]);
            $rows .= '<tr><td>' . $this->e($o['title']) . '</td><td class="text-right">' . $count
                . ($total > 0 ? ' <span class="text-muted">(' . (int) round(100 * $count / $total) . ' %)</span>' : '')
                . '</td><td>' . $this->e(implode(', ', $who)) . '</td></tr>';
        }
        $html = '<table class="table table-striped"><thead><tr><th>' . $this->e($this->txt('poll_answer')) . '</th><th class="text-right">'
            . $this->e($this->txt('poll_votes')) . '</th><th>' . $this->e($this->txt('poll_who')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
        $comments = [];
        foreach ($answers as $usrId => $a) {
            if ($a['comment'] !== '') {
                $comments[Html::e($this->name((int) $usrId))] = $this->e($a['comment']);
            }
        }
        if ($comments !== []) {
            ksort($comments);
            $html .= '<h3>' . $this->e($this->txt('poll_comments')) . '</h3>' . $this->render($this->ui->listing()->descriptive($comments));
        }
        $missing = array_map(fn(int $id): string => $this->name($id), PollMailer::open($voters, $answers));
        sort($missing);
        $html .= '<p>' . $this->e($missing === [] ? $this->txt('poll_all_voted') : sprintf($this->txt('poll_missing'), count($missing), implode(', ', $missing))) . '</p>';
        return $this->render($this->ui->panel()->standard(sprintf($this->txt('poll_result'), $total, count($voters)), $this->ui->legacy($html)));
    }

    // ---------------------------------------------------------------------
    // Create, change, invite, remind, delete (class teachers, school management)
    // ---------------------------------------------------------------------

    private function pollForm(?Poll $poll): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        if ($poll !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        }
        $form->setFormAction($this->formAction($poll === null ? 'create' : 'update'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $form->setTitle($this->txt($poll === null ? 'poll_add' : 'poll_edit'));
        $form->setDescription($this->txt('poll_form_info'));

        $question = new \ilTextInputGUI($this->txt('poll_question'), 'question');
        $question->setRequired(true);
        $question->setMaxLength(1000);
        $question->setInfo($this->txt('poll_question_info'));
        $question->setValue($poll?->question ?? '');
        $form->addItem($question);

        $options = new \ilTextWizardInputGUI($this->txt('poll_answers'), 'options');
        $options->setRequired(true);
        $options->setMaxLength(500);
        $options->setInfo($this->txt('poll_answers_info'));
        $options->setValues($poll !== null ? array_map(static fn(array $o): string => $o['title'], $poll->options) : ['', '']);
        $form->addItem($options);

        // everybody of the Kollegium is asked; untick who is not meant (user decision 2026-12-17)
        $kollegium = $this->kollegium();
        $names = [];
        foreach ($kollegium as $usrId) {
            $names[$usrId] = $this->name($usrId);
        }
        asort($names);
        $who = new \ilCheckboxGroupInputGUI($this->txt('poll_participants'), 'participants');
        foreach ($names as $usrId => $name) {
            $who->addOption(new \ilCheckboxOption(Html::e($name), (string) $usrId));
        }
        $who->setValue(array_map('strval', $poll !== null ? $poll->participants($kollegium) : $kollegium));
        $who->setInfo($this->txt('poll_participants_info'));
        $who->setRequired($kollegium !== []);
        $form->addItem($who);

        $multi = new \ilCheckboxInputGUI($this->txt('poll_multi'), 'multi');
        $multi->setInfo($this->txt('poll_multi_form_info'));
        $multi->setChecked($poll?->multi ?? false);
        $form->addItem($multi);

        $deadline = new \ilDateTimeInputGUI($this->txt('poll_deadline'), 'deadline');
        $deadline->setRequired(true);
        $deadline->setInfo($this->txt('poll_deadline_info'));
        $deadline->setDate(new \ilDate($poll?->deadline ?? date('Y-m-d', strtotime('+7 days')), IL_CAL_DATE));
        $form->addItem($deadline);

        $remind = new \ilNumberInputGUI($this->txt('poll_remind_days'), 'remind_days');
        $remind->setMinValue(0);
        $remind->setMaxValue(60);
        $remind->setSize(3);
        $remind->setSuffix($this->txt('poll_days_before'));
        $remind->setInfo($this->txt('poll_remind_days_info'));
        $remind->setValue((string) ($poll?->remindDays ?? 2));
        $form->addItem($remind);

        $delete = new \ilNumberInputGUI($this->txt('poll_delete_days'), 'delete_days');
        $delete->setMinValue(0);
        $delete->setMaxValue(3650);
        $delete->setSize(4);
        $delete->setSuffix($this->txt('poll_days_after'));
        $delete->setInfo($this->txt('poll_delete_days_info'));
        $delete->setValue($poll?->deleteDays !== null ? (string) $poll->deleteDays : '');
        $form->addItem($delete);

        $form->addCommandButton($this->cmd($poll === null ? 'create' : 'update'), $this->txt($poll === null ? 'poll_create' : 'poll_save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function save(?Poll $poll): string
    {
        $form = $this->pollForm($poll);
        $ok = $form->checkInput();
        $titles = $ok ? array_map('strval', (array) $form->getInput('options')) : [];
        $options = Poll::mergeOptions($poll?->options ?? [], $titles);
        if ($ok && count($options) < 2) {
            $form->getItemByPostVar('options')->setAlert($this->txt('poll_answers_min'));
            $ok = false;
        }
        if (!$ok) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $date = $form->getItemByPostVar('deadline')->getDate();
        $deadline = $date instanceof \ilDateTime ? $date->get(IL_CAL_DATE) : date('Y-m-d');
        $deleteRaw = trim((string) $form->getInput('delete_days'));
        $chosen = $form->getInput('participants');
        $participants = array_values(array_intersect($this->kollegium(), array_map('intval', is_array($chosen) ? $chosen : [])));
        $before = $poll !== null ? $this->voters($poll) : [];
        $id = $this->repo()->save(
            $poll,
            $this->objId(),
            trim((string) $form->getInput('question')),
            $options,
            (bool) $form->getInput('multi'),
            $deadline,
            (int) $form->getInput('remind_days'),
            $deleteRaw === '' ? null : max(0, (int) $deleteRaw),
            $this->userId(),
            $participants
        );
        $this->ctrl->setParameter($this->gui, self::PARAM, $id);
        if ($poll === null) {
            // a new poll is sent at once ("Speichern und Einladung senden")
            $this->redirect('invite');
        }
        // somebody added later to a poll already sent gets the invitation now
        $added = array_values(array_diff($participants, $before));
        $updated = $this->repo()->get($id, $this->objId());
        $invited = $poll->sent > 0 && $added !== [] && $updated !== null
            ? (new PollMailer($this->dic->database(), $this->plugin))->send('invite', $this->userId(), $updated, $this->refId(), $added)
            : 0;
        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            $invited > 0 ? sprintf($this->txt('poll_saved_invited'), $invited) : $this->txt('poll_saved'),
            true
        );
        $this->redirect('view');
    }

    private function invite(): never
    {
        $poll = $this->requested();
        if (\SchoolAdministration\Demo\Demo::isDemo($this->objId())) {
            // demo data: as if sent, without a mail (user decision 2026-12-18)
            $this->repo()->setSent($poll->id);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->txt('demo_mail_skipped'), true);
            $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
            $this->redirect('view');
        }
        $count = (new PollMailer($this->dic->database(), $this->plugin))->send('invite', $this->userId(), $poll, $this->refId(), $this->voters($poll));
        if ($count > 0) {
            $this->repo()->setSent($poll->id);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('poll_invited'), $count), true);
        } else {
            $this->failure($this->txt('poll_nobody'), true);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        $this->redirect('view');
    }

    /** "Jetzt erinnern": only who has not voted yet. */
    private function remind(): never
    {
        $poll = $this->requested();
        $open = PollMailer::open($this->voters($poll), $this->repo()->answers($poll->id));
        if (\SchoolAdministration\Demo\Demo::isDemo($this->objId())) {
            $this->repo()->setReminded($poll->id);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->txt('demo_mail_skipped'), true);
            $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
            $this->redirect('view');
        }
        $count = $poll->isOpen($this->today())
            ? (new PollMailer($this->dic->database(), $this->plugin))->send('remind', $this->userId(), $poll, $this->refId(), $open)
            : 0;
        if ($count > 0) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('poll_reminded'), $count), true);
        } else {
            $this->failure($this->txt('poll_nobody_open'), true);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM, $poll->id);
        $this->redirect('view');
    }

    private function confirmDelete(): string
    {
        $poll = $this->requested();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('poll_delete_confirm'));
        $confirm->addItem(self::PARAM, (string) $poll->id, Html::e($poll->question));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): never
    {
        // the confirmation posts "xsa_poll_id[]"
        $body = $this->dic->http()->request()->getParsedBody();
        $raw = is_array($body) ? ($body[self::PARAM] ?? null) : null;
        $id = (int) (is_array($raw) ? ($raw[0] ?? 0) : ($raw ?? 0));
        $poll = $this->repo()->get($id, $this->objId());
        if ($poll !== null) {
            $this->repo()->delete($poll->id);
            $this->success('poll_deleted');
        }
        $this->redirect('show');
    }
}
