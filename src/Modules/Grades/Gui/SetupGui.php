<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Gui;

use SchoolAdministration\Config\TeacherRepository;
use SchoolAdministration\Modules\Absent\CentralAccess;
use SchoolAdministration\Modules\Grades\Data\GradeQuery;
use SchoolAdministration\Modules\Grades\Data\GradeTemplate;
use SchoolAdministration\Modules\Grades\Data\ScaleRepository;
use SchoolAdministration\Modules\Grades\Data\TemplateRepository;
use SchoolAdministration\Modules\Grades\GradeSettings;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Einrichten" of a grade query (creator and school management only):
 * kind and columns (own templates) and the invited teachers (Kollegium).
 * The students always follow Verwaltung › Klassenstammdaten (StudentSync).
 */
final class SetupGui extends GradesPage
{
    public const COMMANDS = [
        'grdSetup', 'grdStart', 'grdSetupSave',
        'grdTeachers', 'grdTeachersSave', 'grdInvite',
        'grdTemplates', 'grdTemplateRename', 'grdTemplateRenameSave', 'grdTemplateConfirmDelete', 'grdTemplateDelete',
    ];

    /** Row actions of the list "Meine Vorlagen". */
    private const NS_TEMPLATE = 'xsa_grdtpl';
    private const P_TEMPLATE = 'xsa_grd_tpl';

    public function execute(string $command): string
    {
        return match ($command) {
            'grdStart' => $this->start(),
            'grdSetupSave' => $this->saveColumns(),
            'grdTeachers' => $this->teachers(),
            'grdTeachersSave' => $this->saveTeachers(),
            'grdInvite' => $this->invite(),
            'grdTemplates' => $this->ownTemplates(),
            'grdTemplateRename' => $this->renameForm($this->ownTemplate())->getHTML(),
            'grdTemplateRenameSave' => $this->renameTemplate(),
            'grdTemplateConfirmDelete' => $this->confirmDeleteTemplate(),
            'grdTemplateDelete' => $this->deleteTemplate(),
            default => $this->columns(),
        };
    }

    // ---------------------------------------------------------------------
    // Kind, columns, scale, options
    // ---------------------------------------------------------------------

    /** @return array<int, GradeTemplate> the user's own templates (user decision 2026-12-16: no templates of the administration) */
    private function templates(): array
    {
        $list = [];
        foreach ((new TemplateRepository($this->dic->database()))->forOwner($this->userId) as $t) {
            if (in_array($t->kind, GradeTemplate::NEW_KINDS, true)) {
                $list[$t->id] = $t;
            }
        }
        return $list;
    }

    /** First page of a new query: the kind or an own template, then "Weiter". */
    private function startForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('grd_q_start'));
        $form->setDescription($this->txt('grd_q_start_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'grdStart'));
        $kind = new \ilRadioGroupInputGUI($this->txt('grd_kind'), 'kind');
        foreach (GradeTemplate::NEW_KINDS as $k) {
            $kind->addOption(new \ilRadioOption($this->txt('grd_kind_' . $k), $k, $this->txt('grd_kind_' . $k . '_info')));
        }
        $kind->setValue(GradeTemplate::KIND_ASSESS);
        $form->addItem($kind);
        if ($this->templates() !== []) {
            $select = new \ilSelectInputGUI($this->txt('grd_q_template_select'), 'template');
            $select->setOptions(['0' => $this->txt('grd_q_template_none')]
                + array_map(static fn(GradeTemplate $t): string => Html::e($t->title), $this->templates()));
            $select->setInfo($this->txt('grd_q_template_info'));
            $form->addItem($select);
        }
        $form->addCommandButton('grdStart', $this->txt('grd_q_start_next'));
        return $form;
    }

    /** @return array<int, string> Kollegium: usr id => name */
    private function teacherNames(): array
    {
        $names = [];
        foreach (array_keys($this->kollegium()) as $usrId) {
            $names[$usrId] = $this->userName($usrId);
        }
        return $names;
    }

    private function start(): string
    {
        $q = $this->query();
        $form = $this->startForm();
        if (!$this->isPost() || $q->columns !== [] || !$form->checkInput()) {
            $this->redirect('grdSetup');
        }
        $template = $this->templates()[(int) $form->getInput('template')] ?? null;
        $q->kind = $template?->kind ?? ((string) $form->getInput('kind') === GradeTemplate::KIND_SUBJECTS ? GradeTemplate::KIND_SUBJECTS : GradeTemplate::KIND_ASSESS);
        $names = $this->teacherNames();
        if ($template !== null) {
            $scale = $template->scaleId > 0 ? (new ScaleRepository($this->dic->database()))->get($template->scaleId) : null;
            $q->scale = $scale !== null ? $scale->grades : [];
            $q->useScale = $scale !== null;
            $q->othersVisible = $template->othersVisible;
            $q->mean = $template->mean;
            $q->weighted = $template->weighted;
            if ($q->isSubjects()) {
                // a teacher who is not in this Kollegium is chosen again
                $q->columns = $q->mergeColumns(array_map(
                    static fn(array $c): array => [$c[0], $c[1], isset($names[$c[2] ?? 0]) ? (int) $c[2] : 0],
                    $template->columns
                ));
            }
        }
        if ($q->isAssess()) {
            // every teacher of the suggestion gets her column; changeable in the next form
            $q->columns = $q->teacherColumns(array_intersect_key($names, $this->suggested($q)));
        }
        $this->repo->save($q);
        $this->repo->saveMembers($this->entryId, $q->membersFromColumns());
        $this->ctrl->setParameter($this->gui, 'grd_form', 1);
        $this->redirect('grdSetup');
    }

    private function columnsForm(GradeQuery $q): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('grd_q_columns'));
        $form->setDescription($this->txt('grd_q_columns_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'grdSetupSave'));

        $kind = new \ilNonEditableValueGUI($this->txt('grd_kind'), 'kind_view');
        $kind->setValue($this->txt('grd_kind_' . $q->kind));
        $kind->setInfo($this->txt('grd_kind_' . $q->kind . '_info'));
        $form->addItem($kind);

        $names = $this->teacherNames();
        if ($q->isAssess()) {
            $teachers = new \ilCheckboxGroupInputGUI($this->txt('grd_q_assess_teachers'), 'teachers');
            foreach ($names as $usrId => $name) {
                $teachers->addOption(new \ilCheckboxOption(Html::e($name), (string) $usrId));
            }
            $teachers->setValue(array_map('strval', array_keys($q->membersFromColumns())));
            $teachers->setInfo($this->txt('grd_q_assess_teachers_info'));
            $teachers->setRequired(true);
            $form->addItem($teachers);
        } elseif ($q->isSubjects()) {
            $subjects = new SubjectWizardInputGUI($this->plugin, $this->txt('grd_q_subjects'), 'subjects', $names);
            // a new query starts with the subjects of the class (user decision 2026-12-27), only the teachers are missing
            $subjects->setRows($q->columns !== []
                ? array_map(static fn(array $c): array => [$c['title'], $c['weight'], $c['usr'] ?? 0], $q->columns)
                : array_map(
                    static fn(string $s): array => [$s, 1.0, 0],
                    (new \SchoolAdministration\School\ClassSubjects($this->dic->database(), $this->objId()))->all()
                ));
            $subjects->setInfo($this->txt('grd_q_subjects_info'));
            $subjects->setRequired(true);
            $form->addItem($subjects);
        } else {
            // former kind "alle bewerten": columns as lines
            $columns = new \ilTextAreaInputGUI($this->txt('grd_template_columns'), 'columns');
            $columns->setRows(8);
            $columns->setRequired(true);
            $columns->setInfo($this->txt('grd_q_columns_lines_info'));
            $columns->setValue($q->columnLines());
            $form->addItem($columns);
        }

        // grade scale: "keine" by default (any entry, no mean) or one of the administration (user decision 2026-12-16)
        $scale = new \ilSelectInputGUI($this->txt('grd_template_scale'), 'scale');
        $options = ['0' => $this->txt('grd_q_scale_none')];
        $current = '0';
        $kept = $q->useScale && $q->scale !== [];
        foreach ((new ScaleRepository($this->dic->database()))->all() as $s) {
            $options[(string) $s->id] = Html::e($s->title);
            if ($kept && $s->grades === $q->scale) {
                $current = (string) $s->id;
                $kept = false;
            }
        }
        if ($kept) {
            // the copy differs from every scale of the administration (changed there later)
            $options = ['0' => $options['0'], 'kept' => $this->txt('grd_q_scale_kept')] + $options;
            $current = 'kept';
        }
        $scale->setOptions($options);
        $scale->setValue($current);
        $scale->setInfo($this->txt('grd_q_scale_info'));
        $form->addItem($scale);

        $options = ['others' => [$q->othersVisible, 'grd_others_visible'], 'mean' => [$q->mean, 'grd_mean']];
        if (!$q->isAssess()) {
            // the weights are written to the subjects or columns ("Mathematik = 2")
            $options['weighted'] = [$q->weighted, 'grd_weighted'];
        }
        foreach ($options as $postVar => [$value, $key]) {
            $cb = new \ilCheckboxInputGUI($this->txt($key), $postVar);
            $cb->setInfo($this->txt($key . '_info'));
            $cb->setChecked($value);
            $form->addItem($cb);
        }

        $deadline = new \ilDateTimeInputGUI($this->txt('grd_q_deadline'), 'deadline');
        $deadline->setInfo($this->txt('grd_q_deadline_info'));
        $deadline->setRequired(true);
        if ($q->deadline !== null) {
            $deadline->setDate(new \ilDate($q->deadline, IL_CAL_DATE));
        }
        $form->addItem($deadline);

        $notify = new \ilCheckboxInputGUI($this->txt('grd_q_notify_complete'), 'notify_complete');
        $notify->setInfo($this->txt('grd_q_notify_complete_info'));
        $notify->setChecked($q->notifyComplete);
        $form->addItem($notify);

        $own = new \ilCheckboxInputGUI($this->txt('grd_q_save_own'), 'save_own');
        $own->setInfo($this->txt('grd_q_save_own_info'));
        $ownTitle = new \ilTextInputGUI($this->txt('grd_q_save_own_title'), 'own_title');
        $ownTitle->setMaxLength(255);
        $ownTitle->setValue($this->gui->getEntry()->title);
        $own->addSubItem($ownTitle);
        $form->addItem($own);

        $form->addCommandButton('grdSetupSave', $q->deadline === null ? $this->txt('grd_q_create') : $this->dic->language()->txt('save'));
        return $form;
    }

    private function columns(?\ilPropertyFormGUI $form = null): string
    {
        $q = $this->query();
        $requested = $this->dic->http()->wrapper()->query()->has('grd_form');
        if ($form === null && $q->columns === [] && !$requested && !$q->gradesPerTeacher()) {
            $manage = $this->templates() !== []
                ? '<p><a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'grdTemplates')) . '">' . $this->e($this->txt('grd_tpl_manage')) . ' ›</a></p>'
                : '';
            return $this->intro('grd_q_start_page_info') . $this->startForm()->getHTML() . $manage;
        }
        $this->ctrl->setParameter($this->gui, 'grd_form', 1);
        return $this->intro('grd_q_setup_info') . ($form ?? $this->columnsForm($q))->getHTML();
    }

    private function saveColumns(): string
    {
        $q = $this->query();
        $this->ctrl->setParameter($this->gui, 'grd_form', 1);
        $form = $this->columnsForm($q);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->columns($form);
        }
        $first = $q->deadline === null;
        $names = $this->teacherNames();
        if ($q->isAssess()) {
            $chosen = array_flip(array_map('intval', (array) $form->getInput('teachers')));
            $q->columns = $q->teacherColumns(array_intersect_key($names, $chosen));
        } elseif ($q->isSubjects()) {
            $item = $form->getItemByPostVar('subjects');
            $q->columns = $q->mergeColumns($item instanceof SubjectWizardInputGUI ? $item->getInput() : []);
        } else {
            $parsed = GradeTemplate::parseColumns((string) $form->getInput('columns'));
            if ($parsed['errors'] !== [] || $parsed['columns'] === []) {
                $form->setValuesByPost();
                $form->getItemByPostVar('columns')->setAlert(sprintf($this->txt('grd_template_columns_invalid'), Html::e(implode(', ', $parsed['errors']))));
                $this->message('failure', $this->dic->language()->txt('form_input_not_valid'));
                return $this->columns($form);
            }
            $q->columns = $q->mergeColumns($parsed['columns']);
        }
        $choice = (string) $form->getInput('scale');
        $scale = (int) $choice > 0 ? (new ScaleRepository($this->dic->database()))->get((int) $choice) : null;
        if ($scale !== null) {
            $q->scale = $scale->grades;
            $q->useScale = true;
        } elseif ($choice !== 'kept' || $q->scale === []) {
            // "keine": any entry, no mean
            $q->scale = [];
            $q->useScale = false;
        }
        $q->othersVisible = (bool) $form->getInput('others');
        $q->mean = (bool) $form->getInput('mean');
        $q->weighted = !$q->isAssess() && (bool) $form->getInput('weighted');
        $q->notifyComplete = (bool) $form->getInput('notify_complete');
        $item = $form->getItemByPostVar('deadline');
        $date = $item instanceof \ilDateTimeInputGUI ? $item->getDate() : null;
        $deadline = $date !== null && !$date->isNull() ? $date->get(IL_CAL_DATE) : null;
        if ($deadline !== $q->deadline) {
            // a new deadline: the automatic reminder comes again before it
            $this->repo->setReminded($this->entryId, 0);
        }
        $q->deadline = $deadline;
        $this->repo->save($q);
        if (!$q->gradesPerTeacher()) {
            // who enters grades follows the columns; who stays keeps her invitation
            $this->repo->saveMembers($this->entryId, $q->membersFromColumns());
        }
        $this->repo->touch($this->entryId);

        if ((bool) $form->getInput('save_own')) {
            $title = trim((string) $form->getInput('own_title'));
            $title = $title !== '' ? $title : $this->gui->getEntry()->title;
            $templates = new TemplateRepository($this->dic->database());
            $existing = $templates->findByTitle($this->userId, $title);
            // "bisherige Noten behalten": a template only knows the scales of the administration
            $noScale = $q->useScale && $scale === null && ($existing?->scaleId ?? 0) === 0;
            $templates->save(new GradeTemplate(
                $existing?->id ?? 0,
                $this->userId,
                $title,
                $q->kind,
                $q->useScale ? ($scale?->id ?? ($existing?->scaleId ?? 0)) : 0,
                // "Einschätzung": the teachers come from the Kollegium of the next class
                $q->isAssess() ? [] : array_map(static fn(array $c): array => [$c['title'], $c['weight'], $c['usr'] ?? 0], $q->columns),
                $q->othersVisible,
                $q->mean,
                $q->weighted
            ));
            $this->message('success', sprintf($this->txt($first ? 'grd_q_created_own' : 'grd_q_saved_own'), Html::e($title))
                . ($noScale ? ' ' . $this->txt('grd_q_own_no_scale') : ''), true);
        } else {
            $this->message('success', $this->txt($first ? 'grd_q_created' : 'grd_q_saved'), true);
        }
        $this->redirect('grdSetup');
    }

    // ---------------------------------------------------------------------
    // Meine Vorlagen: rename and delete the user's own templates
    // ---------------------------------------------------------------------

    private function ownTemplates(): string
    {
        $back = $this->ui->button()->standard($this->txt('grd_tpl_back'), $this->ctrl->getLinkTarget($this->gui, 'grdSetup'));
        $html = $this->intro('grd_tpl_info');
        $records = [];
        foreach ($this->templates() as $t) {
            $records[] = [
                'id' => (string) $t->id,
                'data' => ['title' => ListTable::text($t->title), 'kind' => ListTable::text($this->txt('grd_kind_' . $t->kind))],
                'sort' => ['title' => $t->title],
            ];
        }
        if ($records === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('grd_tpl_none'))->withButtons([$back]));
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_grd_templates', $this->txt('grd_tpl_title'), [
            'title' => $column->text($this->dic->language()->txt('title')),
            'kind' => $column->text($this->txt('grd_kind')),
        ], $records))
            ->withRowAction('rename', $this->txt('grd_tpl_rename'), $this->ctrl->getLinkTarget($this->gui, 'grdTemplateRename'), self::NS_TEMPLATE)
            ->withRowAction('delete', $this->dic->language()->txt('delete'), $this->ctrl->getLinkTarget($this->gui, 'grdTemplateConfirmDelete'), self::NS_TEMPLATE)
            ->render() . '<p>' . $this->render($back) . '</p>';
    }

    /** The requested template, only one of the user's own. */
    private function ownTemplate(): GradeTemplate
    {
        $id = ListTable::getRequestedId(self::NS_TEMPLATE);
        if ($id <= 0) {
            $id = (int) ($this->dic->http()->wrapper()->query()->has(self::P_TEMPLATE)
                ? $this->dic->http()->wrapper()->query()->retrieve(self::P_TEMPLATE, $this->dic->refinery()->kindlyTo()->int())
                : 0);
        }
        $template = $this->templates()[$id] ?? null;
        if ($template === null) {
            $this->redirect('grdTemplates');
        }
        $this->ctrl->setParameter($this->gui, self::P_TEMPLATE, $template->id);
        return $template;
    }

    private function renameForm(GradeTemplate $t): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('grd_tpl_rename'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'grdTemplateRenameSave'));
        $title = new \ilTextInputGUI($this->txt('grd_tpl_name'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(255);
        $title->setValue($t->title);
        $title->setInfo($this->txt('grd_tpl_name_info'));
        $form->addItem($title);
        $form->addCommandButton('grdTemplateRenameSave', $this->dic->language()->txt('save'));
        $form->addCommandButton('grdTemplates', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function renameTemplate(): string
    {
        $t = $this->ownTemplate();
        $form = $this->renameForm($t);
        if (!$this->isPost() || !$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $title = trim((string) $form->getInput('title'));
        $other = (new TemplateRepository($this->dic->database()))->findByTitle($this->userId, $title);
        if ($other !== null && $other->id !== $t->id) {
            $form->getItemByPostVar('title')->setAlert($this->txt('grd_tpl_name_taken'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $t->title = $title;
        (new TemplateRepository($this->dic->database()))->save($t);
        $this->message('success', $this->txt('grd_tpl_renamed'), true);
        $this->redirect('grdTemplates');
    }

    private function confirmDeleteTemplate(): string
    {
        $t = $this->ownTemplate();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'grdTemplateDelete'));
        $confirm->setHeaderText($this->txt('grd_tpl_confirm_delete'));
        $confirm->addItem('id', (string) $t->id, $this->e($t->title));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'grdTemplateDelete');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'grdTemplates');
        return $confirm->getHTML();
    }

    private function deleteTemplate(): string
    {
        if (!$this->isPost()) {
            $this->redirect('grdTemplates');
        }
        $t = $this->ownTemplate();
        // queries made from it keep their columns: they are copies
        (new TemplateRepository($this->dic->database()))->delete($t->id);
        $this->message('success', $this->txt('grd_tpl_deleted'), true);
        $this->redirect('grdTemplates');
    }

    // ---------------------------------------------------------------------
    // Invited teachers (Kollegium)
    // ---------------------------------------------------------------------

    /** @return array<int, array{usr_id: int, class_teacher: bool}> */
    private function kollegium(): array
    {
        $all = (new TeacherRepository($this->dic->database(), $this->objId()))->all();
        uasort($all, fn(array $a, array $b): int => strcoll(mb_strtolower($this->userName($a['usr_id'])), mb_strtolower($this->userName($b['usr_id']))));
        return $all;
    }

    /**
     * Preselection while nobody is invited (setting "Wer nimmt teil?"): the
     * class teachers or the whole Kollegium (one object = one class).
     * Subjects are ticked by hand.
     *
     * @return array<int, list<int>> usr id => column ids
     */
    private function suggested(GradeQuery $q): array
    {
        $onlyClassTeachers = (new GradeSettings())->audience() === GradeSettings::AUDIENCE_CLASS;
        $members = [];
        foreach ($this->kollegium() as $usrId => $t) {
            if ((!$onlyClassTeachers || $t['class_teacher']) && $usrId !== $q->createdBy) {
                $members[$usrId] = [];
            }
        }
        return $members;
    }

    private function teachersForm(GradeQuery $q): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('grd_q_teachers'));
        $form->setDescription($this->txt($q->isSubjects() ? 'grd_q_teachers_info_subjects' : 'grd_q_teachers_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'grdTeachersSave'));
        $members = $this->repo->members($this->entryId);
        $invited = $this->repo->invited($this->entryId);
        $preset = $members === [] ? $this->suggested($q) : $members;
        foreach ($this->kollegium() as $usrId => $t) {
            $label = $this->userName($usrId);
            if (($invited[$usrId] ?? 0) > 0) {
                $label .= ' – ' . sprintf($this->txt('grd_q_invited_on'), date('d.m.Y', $invited[$usrId]));
            }
            $cb = new \ilCheckboxInputGUI(Html::e($label), 'm_' . $usrId);
            $cb->setChecked(isset($preset[$usrId]));
            if ($q->isSubjects() && $q->columns !== []) {
                $cols = new \ilCheckboxGroupInputGUI($this->txt('grd_q_teacher_columns'), 'c_' . $usrId);
                foreach ($q->columns as $c) {
                    $cols->addOption(new \ilCheckboxOption(Html::e($c['title']), (string) $c['id']));
                }
                $cols->setValue(array_map('strval', $preset[$usrId] ?? []));
                $cb->addSubItem($cols);
            }
            $form->addItem($cb);
        }
        $form->addCommandButton('grdTeachersSave', $this->dic->language()->txt('save'));
        return $form;
    }

    private function teachers(?\ilPropertyFormGUI $form = null): string
    {
        $q = $this->query();
        $html = $this->intro('grd_q_teachers_page_info');
        $staff = \ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())
            ? $this->ui->button()->standard($this->txt('grd_q_to_kollegium'), ReturnTo::link($this->gui, 'teachers_show', 'grdTeachers'))
            : null;
        if ($this->kollegium() === []) {
            $box = $this->ui->messageBox()->info($this->txt('grd_q_no_kollegium') . ($staff === null ? ' ' . $this->txt('grd_q_no_kollegium_ask') : ''));
            if ($staff !== null) {
                $box = $box->withButtons([$staff]);
            }
            return $html . $this->render($box);
        }
        if ($staff !== null) {
            // somebody is missing in the list below: the tab is not visible from here
            $this->dic->toolbar()->addComponent($staff);
        }
        if (!$q->gradesPerTeacher()) {
            return $this->intro('grd_q_teachers_page_info_columns') . $this->membersList($q);
        }
        if ($this->repo->members($this->entryId) === []) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('grd_q_teachers_suggested')));
        } else {
            $html .= $this->inviteBox($q);
        }
        return $html . ($form ?? $this->teachersForm($q))->getHTML();
    }

    /**
     * "Einschätzung" and "Fächer": who enters grades follows the columns
     * (tab "Spalten"); here only who is invited, with "Einladung senden".
     */
    private function membersList(GradeQuery $q): string
    {
        $members = $this->repo->members($this->entryId);
        $setup = $this->ui->button()->standard($this->txt('grd_q_missing_columns_button'), $this->ctrl->getLinkTarget($this->gui, 'grdSetup'));
        if ($members === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('grd_q_members_none'))->withButtons([$setup]));
        }
        $titles = [];
        foreach ($q->columns as $c) {
            $titles[$c['id']] = $c['title'];
        }
        $invited = $this->repo->invited($this->entryId);
        $records = [];
        foreach ($members as $usrId => $columns) {
            $name = $this->userName($usrId);
            $records[] = [
                'id' => (string) $usrId,
                'data' => [
                    'name' => ListTable::text($name),
                    'columns' => ListTable::text(implode(', ', array_filter(array_map(static fn(int $id): string => $titles[$id] ?? '', $columns)))),
                    'invited' => ListTable::text(($invited[$usrId] ?? 0) > 0 ? date('d.m.Y', $invited[$usrId]) : $this->txt('grd_q_not_invited')),
                ],
                'sort' => ['name' => mb_strtolower($name)],
            ];
        }
        $column = $this->ui->table()->column();
        $table = (new ListTable('xsa_grd_members', $this->txt('grd_q_teachers'), [
            'name' => $column->text($this->txt('grd_q_teacher')),
            'columns' => $column->text($this->txt($q->isSubjects() ? 'grd_q_subjects' : 'grd_tab_columns')),
            'invited' => $column->text($this->txt('grd_q_invited')),
        ], $records, 100))->render();
        return $this->inviteBox($q) . $table;
    }

    /** @return list<int> invited teachers without the invitation mail */
    private function notInvited(): array
    {
        return array_keys(array_filter($this->repo->invited($this->entryId), static fn(int $t): bool => $t === 0));
    }

    /** "n teachers have no invitation yet" with the button; only when the query can be filled in. */
    private function inviteBox(GradeQuery $q): string
    {
        $open = $this->notInvited();
        if ($open === []) {
            return '';
        }
        if ($q->columns === [] || $this->repo->students($this->entryId) === []) {
            return $this->render($this->ui->messageBox()->info(sprintf($this->txt('grd_q_invite_later'), count($open))));
        }
        $button = $this->ui->button()->primary($this->txt('grd_q_invite'), $this->ctrl->getLinkTarget($this->gui, 'grdInvite'));
        return $this->render($this->ui->messageBox()->info(sprintf($this->txt('grd_q_invite_open'), count($open)))->withButtons([$button]));
    }

    private function invite(): string
    {
        $q = $this->query();
        if ($q->columns === [] || $this->repo->students($this->entryId) === []) {
            $this->redirect('grdTeachers');
        }
        if ($q->deadline === null) {
            // the invitation names the date
            $this->message('failure', $this->txt('grd_q_deadline_missing'), true);
            $this->redirect('grdTeachers');
        }
        if (\SchoolAdministration\Demo\Demo::isDemo($this->gui->getEntry()->objId)) {
            // demo data: as if sent, without a mail (user decision 2026-12-18)
            $this->repo->markInvited($this->entryId, array_map('intval', $this->notInvited()));
            $this->message('info', $this->txt('demo_mail_skipped'), true);
            $this->redirect('grdTeachers');
        }
        $sent = (new \SchoolAdministration\Modules\Grades\GradeMailer($this->dic->database(), $this->plugin))
            ->send('invite', $this->userId, $this->gui->getEntry(), $q, $this->gui->getRefId(), $this->notInvited());
        if ($sent === []) {
            $this->message('failure', $this->txt('grd_q_invite_failed'), true);
        } else {
            $this->repo->markInvited($this->entryId, $sent);
            $this->message('success', sprintf($this->txt('grd_q_invite_sent'), count($sent)), true);
        }
        $this->redirect('grdTeachers');
    }

    private function saveTeachers(): string
    {
        $q = $this->query();
        $form = $this->teachersForm($q);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->teachers($form);
        }
        $members = [];
        foreach (array_keys($this->kollegium()) as $usrId) {
            if ((bool) $form->getInput('m_' . $usrId)) {
                $members[$usrId] = $q->isSubjects() ? array_map('intval', (array) $form->getInput('c_' . $usrId)) : [];
            }
        }
        $this->repo->saveMembers($this->entryId, $members);
        $this->repo->touch($this->entryId);
        $this->message('success', sprintf($this->txt('grd_q_teachers_saved'), count($members)), true);
        $this->redirect('grdTeachers');
    }
}
