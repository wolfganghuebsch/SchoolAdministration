<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Verwaltung › Kollegium: the teachers of this object, i.e. of this class
 * (user decision 2026-12-16). Added like members in core (name with
 * autocomplete, "Hinzufügen"); per row ONE core toggle "Klassenlehrkraft"
 * (saves at once) and "Entfernen". Class teachers and the school management
 * may do everything (School\Staff). No upload: a class has only a few
 * teachers (user decision 2026-12-16). Only accounts with "write" on the object through
 * their ILIAS roles are taken.
 */
final class TeachersTab extends ConfigTab
{
    private const NS = 'xsa_teacher';
    private const PARAM = 'xsa_usr';

    public function getId(): string
    {
        return 'teachers';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'mail' => $this->mail(),
            'add' => $this->add(),
            'classTeacherOn' => $this->setClassTeacher(true),
            'classTeacherOff' => $this->setClassTeacher(false),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function repo(): TeacherRepository
    {
        return new TeacherRepository($this->dic->database(), $this->gui->getSchoolObjId());
    }

    /** Only accounts with "write" on the object (through their ILIAS roles) can be in the list. */
    private function mayEdit(int $usrId): bool
    {
        // an object of an ILIAS group lets a person in only once she is in the list: here only the ILIAS roles count
        if (\SchoolAdministration\School\Staff::isRestricted($this->gui->getSchoolObjId())) {
            return $this->dic->rbac()->system()->checkAccessOfUser($usrId, 'write', $this->gui->getSchoolRefId())
                && !\ilObjSchoolAdministrationAccess::isBlocked($usrId);
        }
        return $this->dic->access()->checkAccessOfUser($usrId, 'write', '', $this->gui->getSchoolRefId());
    }

    private function groupRefId(): int
    {
        return \SchoolAdministration\School\Staff::groupOf($this->gui->getSchoolObjId());
    }

    /** Like adding members in core: name with autocomplete and one button in the toolbar. */
    private function toolbar(): void
    {
        $toolbar = $this->dic->toolbar();
        $toolbar->setFormAction($this->formAction('add'));
        $login = new \ilTextInputGUI($this->txt('cfg_teachers_add'), 'login');
        $login->setSize(30);
        $login->setDataSource($this->ctrl->getLinkTargetByClass(
            [\ilSchoolAdministrationManageGUI::class, \ilRepositorySearchGUI::class],
            'doUserAutoComplete',
            '',
            true
        ));
        $toolbar->addInputItem($login, true);
        $toolbar->addFormButton($this->txt('cfg_teachers_add_button'), $this->cmd('add'));
        if ($this->gui instanceof \ilSchoolAdministrationManageGUI && $this->repo()->all() !== []) {
            $toolbar->addSeparator();
            $toolbar->addComponent($this->ui->button()->standard($this->txt('cfg_teachers_mail_all'), $this->link('mail')));
        }
    }

    /** "E-Mail an alle Lehrkräfte": ILIAS mail editor with their logins (like "Mail an Mitglieder" of a course). */
    private function mail(): never
    {
        $logins = [];
        foreach (array_keys($this->repo()->all()) as $usrId) {
            $login = (string) \ilObjUser::_lookupLogin((int) $usrId);
            if ($login !== '') {
                $logins[] = $login;
            }
        }
        \SchoolAdministration\School\Gui\MailLink::open($this->gui, $this->cmd('show'), $logins, [], [], $this->plugin);
    }

    private function show(): string
    {
        $this->toolbar();
        $html = Intro::html($this->plugin, $this->groupRefId() > 0 ? 'grp_teachers_info' : 'cfg_teachers_info');
        $this->repo()->adoptOld();
        $teachers = $this->repo()->all();
        if ($teachers === []) {
            return $html . $this->info($this->txt('cfg_teachers_none'));
        }
        uksort($teachers, fn(int $a, int $b): int => strcoll(mb_strtolower($this->name($a)), mb_strtolower($this->name($b))));
        $rows = '';
        foreach ($teachers as $usrId => $t) {
            $name = $this->name($usrId);
            $this->ctrl->setParameter($this->gui, self::PARAM, $usrId);
            $toggle = $this->ui->button()->toggle('', $this->link('classTeacherOn'), $this->link('classTeacherOff'), $t['class_teacher'])
                ->withAriaLabel(sprintf($this->txt('cfg_teachers_class_teacher_aria'), Html::e($name)));
            $remove = $this->ui->button()->shy($this->txt('cfg_teachers_remove'), $this->link('confirmDelete'));
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $rows .= '<tr><th scope="row">' . $this->e($name) . '</th>'
                . '<td>' . ($t['group'] === 'admin' ? $this->e($this->txt('grp_teacher_admin')) : $this->render($toggle)) . '</td>'
                . '<td>' . ($t['group'] === '' ? $this->render($remove) : $this->e($this->txt('grp_teacher_from_group'))) . '</td></tr>';
        }
        return $html . '<div class="table-responsive"><table class="table table-condensed table-striped"><thead><tr>'
            . '<th scope="col">' . $this->e($this->txt('cfg_teachers_name')) . '</th>'
            . '<th scope="col">' . $this->e($this->txt('cfg_teachers_class_teacher')) . '</th>'
            . '<th scope="col"><span class="sr-only">' . $this->e($this->lng('actions')) . '</span></th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    private function add(): string
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $logins = array_filter(array_map('trim', explode(',', is_array($body) ? (string) ($body['login'] ?? '') : '')));
        $repo = $this->repo();
        $added = 0;
        $problems = [];
        foreach ($logins as $login) {
            $usrId = (int) \ilObjUser::_lookupId($login);
            if ($usrId <= 0) {
                $problems[] = sprintf($this->txt('cfg_teachers_login_unknown_name'), $login);
                continue;
            }
            if (!$this->mayEdit($usrId)) {
                $problems[] = sprintf($this->txt('mng_teacher_no_write'), $this->name($usrId));
                continue;
            }
            if ($repo->get($usrId) === null) {
                $repo->save($usrId, false);
                $added++;
            }
        }
        $tpl = $this->dic->ui()->mainTemplate();
        if ($problems !== []) {
            $tpl->setOnScreenMessage('failure', $this->e(implode(' ', $problems)), true);
        } elseif ($added > 0) {
            $tpl->setOnScreenMessage('success', sprintf($this->txt('cfg_teachers_added'), $added), true);
        }
        $this->redirect('show');
    }

    private function setClassTeacher(bool $on): string
    {
        $teacher = $this->requested();
        // an administrator of the group is always a class teacher
        if ($teacher !== null && $teacher['group'] !== 'admin') {
            $this->repo()->save($teacher['usr_id'], $on);
        }
        $this->redirect('show');
    }

    /** "Nachname, Vorname" of an account, the login if it has no name. */
    private function name(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['lastname'] ?? '') . ', ' . ($n['firstname'] ?? ''), ', ');
        return $name !== '' ? $name : (string) \ilObjUser::_lookupLogin($usrId);
    }

    /** @return array{usr_id: int, class_teacher: bool}|null */
    private function requested(): ?array
    {
        $id = ListTable::getRequestedId(self::NS);
        return $this->repo()->get($id > 0 ? $id : $this->queryInt(self::PARAM));
    }

    private function confirmDelete(): string
    {
        $teacher = $this->requested();
        if ($teacher === null || $teacher['group'] !== '') {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $teacher['usr_id']);
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('cfg_teachers_confirm_delete'));
        $confirm->addItem('id', (string) $teacher['usr_id'], $this->e($this->name($teacher['usr_id'])));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $teacher = $this->requested();
        if ($teacher !== null && $teacher['group'] === '') {
            $this->repo()->delete($teacher['usr_id']);
        }
        $this->success('cfg_teachers_deleted');
        $this->redirect('show');
    }
}
