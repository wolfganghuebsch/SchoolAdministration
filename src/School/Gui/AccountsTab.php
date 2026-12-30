<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Schüler*innen › ILIAS-Konten (user decision 2026-12-17): which ILIAS
 * account belongs to which student. The plugin searches only the members
 * of the chosen courses/groups and PROPOSES (same e-mail, else same name,
 * only if exactly one fits); a class teacher or the school management
 * confirms. Only confirmed links are used (mails, "Meine Abgaben"). A
 * student without an account stays without mails and can be linked later.
 * Every change is logged.
 */
final class AccountsTab extends ConfigTab
{
    use SingleView;

    private const NS = 'xsa_acc';
    private const P_STUDENT = 'xsa_acc_student';
    /** Actions everybody who may use the tabs may do (the others: class teachers, school management). */
    private const READ_ACTIONS = ['show'];

    public function getId(): string
    {
        return 'accounts';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        if (!in_array($action, self::READ_ACTIONS, true) && !$this->mayEdit()) {
            $this->failure($this->lng('permission_denied'), true);
            $this->redirect('show');
        }
        return match ($action) {
            'sources' => $this->sourcesForm()->getHTML(),
            'saveSources' => $this->saveSources(),
            'confirm' => $this->confirm(),
            'confirmAll' => $this->confirmAll(),
            'choose' => $this->chooseForm()->getHTML(),
            'saveChoice' => $this->saveChoice(),
            'none' => $this->none(),
            'unlink' => $this->unlink(),
            default => $this->show(),
        };
    }

    /** Class teachers and the school management (while the Kollegium is empty: who may use the tabs). */
    private function mayEdit(): bool
    {
        return self::mayConfirm($this->gui->getSchoolObjId(), $this->gui->getSchoolRefId(), (int) $this->dic->user()->getId());
    }

    private function links(): AccountLinks
    {
        return new AccountLinks($this->dic->database(), $this->gui->getSchoolObjId());
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    private function account(int $usrId): string
    {
        $login = (string) \ilObjUser::_lookupLogin($usrId);
        if ($login === '') {
            return $this->txt('acc_link_deleted');
        }
        $n = \ilObjUser::_lookupName($usrId);
        return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? '')) . ' (' . $login . ')';
    }

    private function containerTitle(int $refId): string
    {
        return (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId));
    }

    // ---------------------------------------------------------------------
    // List
    // ---------------------------------------------------------------------

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'acc_link_info');
        $links = $this->links();
        $sources = $links->sources();
        $edit = $this->mayEdit();
        if ($sources === []) {
            $box = $this->ui->messageBox()->info($this->txt('acc_no_source'));
            return $html . $this->render($edit ? $box->withButtons([$this->ui->button()->primary($this->txt('acc_choose_source'), $this->link('sources'))]) : $box);
        }
        $students = $this->editor()->students();
        // the members are searched anew each time the page is opened
        $links->sync($students, $this->editor()->map());
        $all = $links->all();
        $members = array_flip($links->members());

        $titles = array_map(fn(int $r): string => $this->containerTitle($r), $sources);
        $html .= '<p>' . $this->e(sprintf($this->txt('acc_searched_in'), implode(', ', $titles))) . '</p>';
        if ($edit) {
            $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('acc_change_source'), $this->link('sources')));
        }

        $proposed = 0;
        $gone = 0;
        $records = [];
        foreach ($students as $s) {
            $link = $all[$s->id] ?? null;
            $state = $link['state'] ?? '';
            $account = $state === AccountLinks::PROPOSED || $state === AccountLinks::CONFIRMED ? $this->account($link['usr_id']) : '–';
            if ($state === AccountLinks::PROPOSED) {
                $proposed++;
                $text = sprintf($this->txt('acc_state_proposed'), $this->txt('acc_reason_' . $link['reason']));
            } elseif ($state === AccountLinks::CONFIRMED) {
                $text = sprintf($this->txt('acc_state_confirmed'), date('d.m.Y', $link['changed']), $this->initials($link['changed_by']));
                if (!isset($members[$link['usr_id']]) || \ilObjUser::_lookupLogin($link['usr_id']) === '') {
                    $gone++;
                    $text .= ' – ' . $this->txt('acc_gone');
                }
            } elseif ($state === AccountLinks::NONE) {
                $text = $this->txt('acc_state_none');
            } else {
                $text = $this->txt('acc_state_missing');
            }
            $disabled = match ($state) {
                AccountLinks::PROPOSED => ['unlink'],
                AccountLinks::CONFIRMED => ['confirm', 'none'],
                AccountLinks::NONE => ['confirm', 'none'],
                default => ['confirm', 'unlink'],
            };
            $records[] = [
                'id' => (string) $s->id,
                'data' => [
                    'name' => ListTable::text(trim($s->lastName() . ', ' . $s->firstName(), ', ')),
                    'account' => ListTable::text($account),
                    'state' => ListTable::text($text),
                ],
                'sort' => ['state' => (string) (['proposed' => 0, '' => 1, 'none' => 2, 'confirmed' => 3][$state] ?? 4)],
                'disabled' => $edit ? $disabled : ['confirm', 'choose', 'none', 'unlink'],
            ];
        }
        usort($records, static fn(array $a, array $b): int => strcmp($a['sort']['state'], $b['sort']['state']));
        if ($proposed > 0 || $gone > 0) {
            $parts = [];
            if ($proposed > 0) {
                $parts[] = sprintf($this->txt('acc_check_proposed'), $proposed);
            }
            if ($gone > 0) {
                $parts[] = sprintf($this->txt('acc_check_gone'), $gone);
            }
            $box = $this->ui->messageBox()->info(implode(' ', $parts));
            if ($proposed > 0 && $edit) {
                $box = $box->withButtons([$this->ui->button()->primary(sprintf($this->txt('acc_confirm_all'), $proposed), $this->link('confirmAll'))]);
            }
            $html .= $this->render($box);
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_accounts', $this->txt('mng_sub_accounts'), [
            'name' => $column->text($this->txt('acc_col_student')),
            'account' => $column->text($this->txt('acc_col_account')),
            'state' => $column->text($this->txt('acc_col_state')),
        ], $records, 200);
        if ($edit) {
            $table = $table->withRowAction('confirm', $this->txt('acc_confirm'), $this->link('confirm'), self::NS)
                ->withRowAction('choose', $this->txt('acc_choose'), $this->link('choose'), self::NS)
                ->withRowAction('none', $this->txt('acc_none'), $this->link('none'), self::NS)
                ->withRowAction('unlink', $this->txt('acc_unlink'), $this->link('unlink'), self::NS)
                ->withStandardAction('confirm', $this->txt('acc_confirm_marked'), $this->link('confirm'), self::NS);
        }
        return $html . $table->render();
    }

    private function initials(int $usrId): string
    {
        if ($usrId <= 0) {
            return '–';
        }
        $n = \ilObjUser::_lookupName($usrId);
        return trim(($n['firstname'] ?? '') . ' ' . ($n['lastname'] ?? ''));
    }

    /** @return list<int> requested student ids of active students; "all" = every row */
    private function requested(): array
    {
        $ids = ListTable::getRequestedIds(self::NS);
        $active = [];
        foreach ($this->editor()->students() as $s) {
            $active[$s->id] = true;
        }
        if (in_array('ALL_OBJECTS', $ids, true)) {
            return array_keys($active);
        }
        return array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => isset($active[$id])));
    }

    // ---------------------------------------------------------------------
    // Changes (class teachers, school management)
    // ---------------------------------------------------------------------

    private function confirm(): never
    {
        $links = $this->links();
        $all = $links->all();
        $count = 0;
        foreach ($this->requested() as $sid) {
            $link = $all[$sid] ?? null;
            if ($link !== null && $link['state'] === AccountLinks::PROPOSED) {
                $links->confirm($sid, $link['usr_id'], $link['reason'], $this->userId());
                $count++;
            }
        }
        if ($count > 0) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('acc_confirmed'), $count), true);
        } else {
            $this->failure($this->txt('acc_nothing_to_confirm'), true);
        }
        $this->redirect('show');
    }

    /** "Alle Vorschläge übernehmen": every open proposal of an active student. */
    private function confirmAll(): never
    {
        $links = $this->links();
        $all = $links->all();
        $count = 0;
        foreach ($this->editor()->students() as $s) {
            $link = $all[$s->id] ?? null;
            if ($link !== null && $link['state'] === AccountLinks::PROPOSED) {
                $links->confirm($s->id, $link['usr_id'], $link['reason'], $this->userId());
                $count++;
            }
        }
        if ($count > 0) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('acc_confirmed'), $count), true);
        } else {
            $this->failure($this->txt('acc_nothing_to_confirm'), true);
        }
        $this->redirect('show');
    }

    /** Who confirms: class teachers and the school management (while the Kollegium is empty: who may use the tabs). */
    public static function mayConfirm(int $objId, int $refId, int $userId): bool
    {
        return SchoolAccess::mayAdminister($refId, $userId) && (Staff::isLead($objId, $refId, $userId) || !Staff::isSetUp($objId));
    }

    private function none(): never
    {
        $links = $this->links();
        $all = $links->all();
        foreach ($this->requested() as $sid) {
            $links->none($sid, $all[$sid]['usr_id'] ?? 0, $this->userId());
        }
        $this->success('acc_saved');
        $this->redirect('show');
    }

    private function unlink(): never
    {
        $links = $this->links();
        foreach ($this->requested() as $sid) {
            $links->unlink($sid, $this->userId());
        }
        $this->success('acc_unlinked');
        $this->redirect('show');
    }

    /** "Anderes Konto wählen": only members of the courses/groups not linked to another student. */
    private function chooseForm(): \ilPropertyFormGUI
    {
        $sid = $this->requested()[0] ?? $this->queryInt(self::P_STUDENT);
        $student = $this->editor()->student($sid);
        if ($student === null || $this->editor()->isArchived($sid)) {
            $this->redirect('show');
        }
        $links = $this->links();
        $taken = [];
        foreach ($links->all() as $other => $link) {
            if ($other !== $sid && $link['state'] === AccountLinks::CONFIRMED) {
                $taken[$link['usr_id']] = true;
            }
        }
        $options = [];
        foreach ($links->members() as $usrId) {
            if (!isset($taken[$usrId])) {
                $options[(string) $usrId] = $this->account($usrId);
            }
        }
        asort($options);
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $sid);
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('saveChoice'));
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, null);
        $form->setTitle(sprintf($this->txt('acc_choose_title'), Html::e(trim($student->firstName() . ' ' . $student->lastName()))));
        $select = new \ilSelectInputGUI($this->txt('acc_col_account'), 'usr');
        $select->setOptions(['' => $this->lng('please_select')] + Html::options($options));
        $select->setRequired(true);
        $select->setInfo($this->txt('acc_choose_info'));
        $current = $links->all()[$sid] ?? null;
        if ($current !== null && $current['state'] !== AccountLinks::NONE) {
            $select->setValue((string) $current['usr_id']);
        }
        $form->addItem($select);
        $form->addCommandButton($this->cmd('saveChoice'), $this->txt('acc_choose_save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function saveChoice(): string
    {
        $sid = $this->queryInt(self::P_STUDENT);
        $form = $this->chooseForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $usrId = (int) $form->getInput('usr');
        if (!in_array($usrId, $this->links()->members(), true)) {
            $this->failure($this->txt('acc_not_member'), true);
            $this->redirect('show');
        }
        $this->links()->confirm($sid, $usrId, 'manual', $this->userId());
        $this->success('acc_saved');
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // Courses and groups searched
    // ---------------------------------------------------------------------

    private function sourcesForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('saveSources'));
        $form->setTitle($this->txt('acc_source_title'));
        $chosen = $this->links()->sources();
        // the own courses and groups of the user, and those chosen before
        $refs = [];
        foreach (\ilParticipants::_getMembershipByType($this->userId(), ['crs', 'grp']) as $objId) {
            foreach (\ilObject::_getAllReferences((int) $objId) as $refId) {
                if (!\ilObject::_isInTrash((int) $refId)) {
                    $refs[(int) $refId] = true;
                }
            }
        }
        foreach ($chosen as $refId) {
            $refs[$refId] = true;
        }
        $input = new \ilCheckboxGroupInputGUI($this->txt('acc_sources'), 'sources');
        $titles = [];
        foreach (array_keys($refs) as $refId) {
            $titles[$refId] = $this->containerTitle($refId);
        }
        asort($titles);
        foreach ($titles as $refId => $title) {
            $type = \ilObject::_lookupType($refId, true);
            $input->addOption(new \ilCheckboxOption(Html::e($title) . ' (' . $this->lng('obj_' . $type) . ')', (string) $refId));
        }
        $input->setValue(array_map('strval', $chosen));
        $input->setInfo($this->txt($titles === [] ? 'acc_sources_none' : 'acc_sources_info'));
        $form->addItem($input);
        $form->addCommandButton($this->cmd('saveSources'), $this->lng('save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function saveSources(): string
    {
        $form = $this->sourcesForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $raw = $form->getInput('sources');
        $allowed = [];
        foreach (\ilParticipants::_getMembershipByType($this->userId(), ['crs', 'grp']) as $objId) {
            foreach (\ilObject::_getAllReferences((int) $objId) as $refId) {
                $allowed[(int) $refId] = true;
            }
        }
        foreach ($this->links()->sources() as $refId) {
            $allowed[$refId] = true;
        }
        $refIds = array_values(array_filter(array_map('intval', is_array($raw) ? $raw : []), static fn(int $r): bool => isset($allowed[$r])));
        $this->links()->setSources($refIds);
        $this->success('acc_sources_saved');
        $this->redirect('show');
    }
}
