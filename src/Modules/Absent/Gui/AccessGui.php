<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Modules\Absent\ClassAccess;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\UI\ListTable;

/**
 * Step "3. Zugriff": who besides the creator sees the class (access list),
 * (own reminder settings: tab "Einstellungen"). Seeing a class also needs "write" on the
 * object and the role check of the administration; the list shows when
 * someone does not pass them.
 */
final class AccessGui extends AbsentPage
{
    public const COMMANDS = ['absAccess', 'absAccessAdd', 'absAccessRemove', 'absReminders', 'absRemindersSave'];
    /** Pages of the tab "Einstellungen". */
    public const ADVANCED = ['absReminders', 'absRemindersSave'];
    public const NS = 'xsa_absacc';
    private const POSTVAR = 'abs_login';

    public function execute(string $command): string
    {
        return match ($command) {
            'absAccessAdd' => $this->add(),
            'absAccessRemove' => $this->remove(),
            'absReminders' => $this->reminders(),
            'absRemindersSave' => $this->saveReminders(),
            default => $this->show(),
        };
    }

    /** One line "add a person" above the list, the list, the step navigation. */
    private function show(): string
    {
        $central = new \SchoolAdministration\Modules\Absent\CentralAccess($this->dic->database());
        if ($central->isSetUp($this->entryId)) {
            // Verwaltung › Kollegium decides: its class teachers and the school management
            $names = array_map(static fn(int $id): string => \ilObjUser::_lookupFullname($id), $central->classTeachers($this->entryId));
            $box = $this->ui->messageBox()->info($this->e(sprintf(
                $this->txt('abs_access_central'),
                $names !== [] ? implode(', ', $names) : $this->txt('abs_access_central_nobody')
            )));
            if (\ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())) {
                $box = $box->withButtons([$this->ui->button()->standard($this->txt('grd_q_to_kollegium'), ReturnTo::link($this->gui, 'teachers_show', 'absAccess'))]);
            }
            return $this->render($box);
        }
        if (!$this->mayManage()) {
            // only the creator (and roles that see all classes) manage the list
            $creator = \ilObjUser::_lookupFullname($this->schoolClass()->createdBy);
            return $this->explanation()
                . $this->render($this->ui->messageBox()->info(sprintf($this->txt('abs_access_managed_by'), $this->e($creator))))
                . $this->table(false);
        }
        $this->addToolbar();
        return $this->explanation() . $this->table(true);
    }

    private function mayManage(): bool
    {
        return (new ClassAccess($this->classes, $this->dic->rbac()->review()))->mayManage($this->entryId, $this->dic->user()->getId());
    }

    /** Like adding members in core: name with autocomplete and one button in the toolbar. */
    private function addToolbar(): void
    {
        $toolbar = $this->dic->toolbar();
        $toolbar->setFormAction($this->ctrl->getFormAction($this->gui, 'absAccessAdd'));
        $login = new \ilTextInputGUI($this->txt('abs_access_user'), self::POSTVAR);
        $login->setSize(30);
        $login->setDataSource($this->ctrl->getLinkTargetByClass(
            [\ilSchoolAdministrationEntryGUI::class, \ilRepositorySearchGUI::class],
            'doUserAutoComplete',
            '',
            true
        ));
        $toolbar->addInputItem($login, true);
        $toolbar->addFormButton($this->txt('abs_access_add_button'), 'absAccessAdd');
    }

    /** Two visible sentences; the three conditions as a list under "Mehr erfahren". */
    private function explanation(): string
    {
        $items = '';
        foreach (['abs_access_rule_list', 'abs_access_rule_write', 'abs_access_rule_roles', 'abs_access_rule_column', 'abs_access_rule_see_all'] as $key) {
            $items .= '<li>' . $this->e($this->txt($key)) . '</li>';
        }
        return \SchoolAdministration\UI\Intro::compose(
            $this->plugin,
            '<p>' . $this->e($this->txt('abs_access_info')) . '</p>',
            '<p>' . $this->e($this->txt('abs_access_rules')) . '</p><ul>' . $items . '</ul>',
            'abs_access_info'
        );
    }

    private function table(bool $manage): string
    {
        $class = $this->schoolClass();
        $access = $this->classes->access($this->entryId);
        // the creator is always on the list (repairs classes taken over from an older version)
        if ($class->createdBy > 0 && !isset($access[$class->createdBy])) {
            $this->classes->setAccess($this->entryId, $class->createdBy);
            $access = $this->classes->access($this->entryId);
        }
        $check = new ClassAccess($this->classes, $this->dic->rbac()->review());
        $refId = $this->gui->getRefId();
        $records = [];
        foreach ($access as $userId => $settings) {
            $name = \ilObjUser::_lookupName($userId);
            $reasons = [];
            if (!$this->dic->access()->checkAccessOfUser($userId, 'write', '', $refId)) {
                $reasons[] = $this->txt('abs_access_no_write');
            }
            if (!$check->passesRoles($userId)) {
                $reasons[] = $this->txt('abs_access_no_role');
            }
            $sees = $reasons === [] ? $this->txt('abs_access_sees_yes') : sprintf($this->txt('abs_access_sees_no'), implode(' ', $reasons));
            $records[] = [
                'id' => (string) $userId,
                'data' => [
                    'name' => ListTable::text(trim(($name['lastname'] ?? '') . ', ' . ($name['firstname'] ?? ''), ', ')
                        . ($userId === $class->createdBy ? ' (' . $this->txt('abs_access_creator') . ')' : '')),
                    'sees' => ListTable::text($sees),
                ],
                'sort' => ['name' => mb_strtolower(($name['lastname'] ?? '') . ' ' . ($name['firstname'] ?? ''))],
                'disabled' => $userId === $class->createdBy ? ['remove'] : [],
            ];
        }
        $column = $this->ui->table()->column();
        $table = new ListTable('xsa_abs_access', $this->txt('abs_access_list'), [
            'name' => $column->text($this->txt('abs_access_name')),
            'sees' => $column->text($this->txt('abs_access_sees')),
        ], $records);
        if (!$manage) {
            return $table->render();
        }
        return $table->withRowAction('remove', $this->txt('abs_access_remove'), $this->ctrl->getLinkTarget($this->gui, 'absAccessRemove'), self::NS)->render();
    }

    private function add(): string
    {
        if ((new \SchoolAdministration\Modules\Absent\CentralAccess($this->dic->database()))->isSetUp($this->entryId)) {
            $this->redirect('absAccess');
        }
        if (!$this->mayManage()) {
            $this->redirect('absAccess');
        }
        $post = $this->dic->http()->wrapper()->post();
        $login = $post->has(self::POSTVAR) ? trim($post->retrieve(self::POSTVAR, $this->dic->refinery()->kindlyTo()->string())) : '';
        $userId = $login !== '' ? (int) \ilObjUser::_lookupId($login) : 0;
        if ($userId <= 0) {
            $this->message('failure', $this->txt($login === '' ? 'abs_access_user_empty' : 'abs_contact_account_unknown'), true);
            $this->redirect('absAccess');
        }
        if (!$this->classes->hasAccess($this->entryId, $userId)) {
            $this->classes->setAccess($this->entryId, $userId);
        }
        $this->classes->touch($this->entryId);
        $this->message('success', sprintf($this->txt('abs_access_added'), \ilObjUser::_lookupFullname($userId)), true);
        $this->redirect('absAccess');
    }

    private function remove(): string
    {
        if (!$this->mayManage()) {
            $this->redirect('absAccess');
        }
        $userId = ListTable::getRequestedId(self::NS);
        $class = $this->schoolClass();
        if ($userId > 0 && $userId !== $class->createdBy) {
            $this->classes->removeAccess($this->entryId, $userId);
            $this->message('success', $this->txt('abs_access_removed'), true);
        }
        $this->redirect('absAccess');
    }

    // ---------------------------------------------------------------------
    // Own reminders for this class
    // ---------------------------------------------------------------------

    private function remindersForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $own = $this->classes->access($this->entryId)[$this->dic->user()->getId()] ?? ['reminders' => true, 'draft_days' => 0, 'next_days' => 0];
        $settings = new AbsentSettings();
        $field = $this->ui->input()->field();
        $days = fn(string $label, int $default, int $value) => $field->numeric($this->txt($label), sprintf($this->txt('abs_my_days_info'), $default))
            ->withValue($value > 0 ? $value : null)
            ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                static fn($v): bool => $v === null || ((int) $v >= 1 && (int) $v <= 365),
                $this->txt('abs_days_range')
            ));
        return $this->ui->input()->container()->form()->standard(
            $this->ctrl->getFormAction($this->gui, 'absRemindersSave'),
            ['mine' => $field->section([
                'on' => $field->checkbox($this->txt('abs_my_reminders'), $this->txt('abs_my_reminders_info'))->withValue($own['reminders']),
                'draft' => $days('abs_my_interval', $settings->draftDays(), $own['draft_days']),
            ], $this->txt('abs_my_section'))]
        )->withSubmitLabel($this->dic->language()->txt('save'));
    }

    private function saveReminders(): string
    {
        // only for people on the list (a "see all" role does not put someone on it)
        if (!$this->classes->hasAccess($this->entryId, $this->dic->user()->getId())) {
            return $this->reminders();
        }
        $form = $this->remindersForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->reminders($form);
        }
        $mine = $data['mine'];
        $this->classes->setAccess(
            $this->entryId,
            $this->dic->user()->getId(),
            (bool) ($mine['on'] ?? false),
            (int) ($mine['draft'] ?? 0),
            0
        );
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->redirect('absReminders');
    }

    /** Tab "Einstellungen" › "Meine Erinnerungen". */
    private function reminders(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        if (!$this->classes->hasAccess($this->entryId, $this->dic->user()->getId())) {
            return $this->render($this->ui->messageBox()->info($this->txt('abs_my_not_listed')));
        }
        return $this->intro('abs_my_info') . $this->render($form ?? $this->remindersForm());
    }
}
