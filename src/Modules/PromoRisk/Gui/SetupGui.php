<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Gui;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\PromoRisk\Data\OwnTemplateRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrEntry;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Einrichten" of a conference: box "Konferenz" (title, conference
 * date, letter date), then box "Fächer" (one field per subject with + and
 * −, from an own template or a Notenabfrage of the class). Only the
 * subjects are worth a template: "Als Vorlage speichern" is in the box
 * "Fächer" (user decision 2026-12-16). "Meine Vorlagen": rename and delete.
 */
final class SetupGui extends PrPage
{
    /** Tab "Einrichten" */
    public const COMMANDS = ['prSetup', 'prSetupSave'];

    /** Tab "Fächer" (with "Fächer aus Datei") */
    public const SUBJECT_COMMANDS = [
        'prSubjects', 'prSubjectsSave', 'prSubjectsTemplate', 'prSubjectsUpload', 'prSubjectsSaveTemplate', 'prSubjectsFromGrades', 'prSubjectsFromClass', 'prSubjectsFromTemplate',
        'prTemplateNew', 'prTemplateNewSave',
        'prTemplates', 'prTemplateRename', 'prTemplateRenameSave', 'prTemplateConfirmDelete', 'prTemplateDelete',
    ];

    private const P_TEMPLATE = 'xsa_pr_tpl';
    private const NS_TEMPLATE = 'xsa_prtpl';

    public function execute(string $command): string
    {
        return match ($command) {
            'prSetupSave' => $this->save(),
            'prSubjectsSave' => $this->saveSubjects(false),
            'prSubjectsSaveTemplate' => $this->saveSubjects(true),
            'prSubjects' => $this->subjectsPage(),
            'prSubjectsTemplate' => $this->downloadList(),
            'prSubjectsUpload' => $this->fromFile(),
            'prSubjectsFromClass' => $this->subjectsPage($this->classSubjects()->all()),
            'prSubjectsFromGrades' => $this->subjectsPage($this->gradeSubjects()),
            'prSubjectsFromTemplate' => $this->fromTemplate(),
            'prTemplateNew' => $this->newTemplateForm()->getHTML(),
            'prTemplateNewSave' => $this->saveNewTemplate(),
            'prTemplates' => $this->ownTemplates(),
            'prTemplateRename' => $this->renameForm($this->ownTemplate())->getHTML(),
            'prTemplateRenameSave' => $this->rename(),
            'prTemplateConfirmDelete' => $this->confirmDelete(),
            'prTemplateDelete' => $this->delete(),
            default => $this->page(),
        };
    }

    private function templates(): OwnTemplateRepository
    {
        return new OwnTemplateRepository($this->dic->database());
    }

    private function classSubjects(): \SchoolAdministration\School\ClassSubjects
    {
        return new \SchoolAdministration\School\ClassSubjects($this->dic->database(), $this->objId());
    }

    /**
     * Subjects of the newest Notenabfrage "Fächer" of this object (its
     * subject columns), [] if there is none.
     *
     * @return list<string>
     */
    private function gradeSubjects(): array
    {
        $db = $this->dic->database();
        $queries = new \SchoolAdministration\Modules\Grades\Data\QueryRepository($db);
        $entries = array_filter(
            (new EntryRepository($db))->getByObject($this->objId()),
            static fn($e): bool => $e->module === \SchoolAdministration\Modules\Grades\GradesModule::ID
        );
        usort($entries, static fn($a, $b): int => $b->id <=> $a->id);
        foreach ($entries as $e) {
            $query = $queries->get($e->id);
            if ($query !== null && $query->isSubjects() && $query->columns !== []) {
                return PrEntry::parseSubjects(implode("\n", array_column($query->columns, 'title')));
            }
        }
        return [];
    }

    /** Box "Konferenz": title, conference date, letter date. */
    private function conferenceForm(PrEntry $entry): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_setup_title'));
        $form->setDescription($this->txt('pr_setup_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prSetupSave'));

        $titleInput = new \ilTextInputGUI($this->dic->language()->txt('title'), 'title');
        $titleInput->setRequired(true);
        $titleInput->setMaxLength(255);
        $titleInput->setInfo($this->txt('pr_setup_entry_title_info'));
        $titleInput->setValue($this->gui->getEntry()->title);
        $form->addItem($titleInput);

        $conference = new \ilDateTimeInputGUI($this->txt('pr_conference_date'), 'conference');
        $conference->setRequired(true);
        $conference->setInfo($this->txt('pr_conference_date_info'));
        if ($entry->conferenceDate !== null) {
            $conference->setDate(new \ilDate($entry->conferenceDate, IL_CAL_DATE));
        }
        $form->addItem($conference);

        $letter = new \ilDateTimeInputGUI($this->txt('pr_letter_date'), 'letter');
        $letter->setRequired(true);
        $letter->setInfo($this->txt('pr_letter_date_info'));
        $letter->setDate(new \ilDate($entry->letterDate !== '' ? $entry->letterDate : date('Y-m-d'), IL_CAL_DATE));
        $form->addItem($letter);

        $form->addCommandButton('prSetupSave', $this->dic->language()->txt('save'));
        return $form;
    }

    /**
     * Box "Fächer": one field per subject with + and − (core text wizard).
     *
     * @param list<string>|null $subjects subjects to fill in (from an own template or a Notenabfrage), else the saved ones
     */
    private function subjectsForm(PrEntry $entry, ?array $subjects = null): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_subjects'));
        $form->setDescription($this->txt('pr_subjects_box_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prSubjectsSave'));
        $list = new \ilTextWizardInputGUI($this->txt('pr_subjects'), 'subjects');
        $list->setMaxLength(100);
        $list->setAllowMove(true);
        $list->setInfo($this->txt('pr_subjects_info'));
        $values = $subjects ?? $entry->subjects;
        $list->setValues($values !== [] ? $values : ['']);
        $form->addItem($list);
        // the class has no subjects yet: entered here once, they are there for the next entry too
        if ($this->classSubjects()->all() === [] && \ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())) {
            $forClass = new \ilCheckboxInputGUI($this->txt('pr_subjects_for_class'), 'for_class');
            $forClass->setInfo($this->txt('pr_subjects_for_class_info'));
            $forClass->setChecked(true);
            $form->addItem($forClass);
        }
        $form->addCommandButton('prSubjectsSave', $this->dic->language()->txt('save'));
        $form->addCommandButton('prSubjectsSaveTemplate', $this->txt('pr_save_own'));
        return $form;
    }

    /** "Aus Vorlage: [Auswahl] Übernehmen" (only if there are own templates). */
    private function templateChoice(array $own): string
    {
        if ($own === []) {
            return '';
        }
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prSubjectsFromTemplate'));
        $select = new \ilSelectInputGUI($this->txt('pr_own_template'), self::P_TEMPLATE);
        $select->setOptions(array_map(static fn(array $t): string => Html::e($t['title']), $own));
        $select->setInfo($this->txt('pr_own_template_info'));
        $form->addItem($select);
        $form->addCommandButton('prSubjectsFromTemplate', $this->txt('pr_own_template_take'));
        return $form->getHTML();
    }

    /** Tab "Einrichten": only the conference. */
    private function page(?\ilPropertyFormGUI $conferenceForm = null): string
    {
        return $this->intro('pr_setup_page_info') . ($conferenceForm ?? $this->conferenceForm($this->entry()))->getHTML();
    }

    /**
     * Tab "Fächer": the subjects (from an own template or a Notenabfrage),
     * below the import with template, upload and the prompt for the AI.
     *
     * @param list<string>|null $subjects subjects to fill in
     */
    private function subjectsPage(?array $subjects = null, ?\ilPropertyFormGUI $subjectsForm = null): string
    {
        $entry = $this->entry();
        $own = $this->templates()->forOwner($this->userId);
        $class = $this->classSubjects()->all();
        if ($subjects === null && $entry->subjects === []) {
            $subjects = $class;
        }
        $html = $this->intro('pr_subjects_page_info') . $this->templateChoice($own);
        if ($class !== [] && $class !== ($subjects ?? $entry->subjects)) {
            $this->dic->toolbar()->addComponent($this->ui->button()->standard(
                $this->txt('pr_subjects_from_class'),
                $this->ctrl->getLinkTarget($this->gui, 'prSubjectsFromClass')
            ));
        }
        if ($this->gradeSubjects() !== []) {
            $this->dic->toolbar()->addComponent($this->ui->button()->standard(
                $this->txt('pr_subjects_from_grades'),
                $this->ctrl->getLinkTarget($this->gui, 'prSubjectsFromGrades')
            ));
        }
        return $html . ($subjectsForm ?? $this->subjectsForm($entry, $subjects))->getHTML()
            . ($own !== [] ? $this->manageLink() : '')
            . $this->fileBox();
    }

    // ---------------------------------------------------------------------
    // Fächer aus Datei: only the subjects (user decision 2026-12-16)
    // ---------------------------------------------------------------------

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prSubjectsUpload'));
        \SchoolAdministration\Config\Gui\TableSource::addTo($form, $this->plugin, 'pr_subjects_file', $this->txt('cfg_list_source'), $this->txt('pr_subjects_file_info'), ['csv', 'xlsx']);
        $form->addCommandButton('prSubjectsUpload', $this->txt('pr_own_template_take'));
        return $form;
    }

    /** Box "Fächer aus Datei": template, upload, prompt for the own AI. */
    private function fileBox(?\ilPropertyFormGUI $form = null): string
    {
        $dir = $this->plugin->getDirectory() . '/resources/';
        $file = $dir . 'promorisk_subjects_prompt_' . ($this->dic->user()->getLanguage() === 'de' ? 'de' : 'en') . '.txt';
        $prompt = trim((string) @file_get_contents(is_file($file) ? $file : $dir . 'promorisk_subjects_prompt_de.txt'));
        $download = $this->ui->button()->standard($this->txt('pr_subjects_template'), $this->ctrl->getLinkTarget($this->gui, 'prSubjectsTemplate'));
        return '<h3>' . $this->e($this->txt('pr_subjects_file_box')) . '</h3>' . $this->intro('pr_subjects_file_box_info')
            . '<p>' . $this->render($download) . '</p>'
            . ($form ?? $this->uploadForm())->getHTML()
            . '<h4>' . $this->e($this->txt('pr_subjects_prompt')) . '</h4>'
            . '<p>' . $this->e($this->txt('pr_subjects_prompt_info')) . '</p>'
            . \SchoolAdministration\UI\CopyText::html('xsa_pr_prompt', $prompt, $this->txt('cfg_prompt_copy'), $this->txt('cfg_prompt_copied'), $this->txt('pr_subjects_prompt'));
    }

    private function downloadList(): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $this->txt('pr_subjects_file_name') . ' ' . $this->classTitle())) . '.xlsx';
        \ilUtil::deliverData(
            \SchoolAdministration\Modules\PromoRisk\Data\SubjectList::build($this->entry()->subjects, $this->txt('pr_subjects')),
            $name,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );
        exit;
    }

    /** The subjects of the file go into the fields; saved only with "Speichern". The file is not kept. */
    private function fromFile(): string
    {
        $form = $this->uploadForm();
        if (!$this->isPost() || !$form->checkInput()) {
            $this->redirect('prSubjects');
        }
        $table = \SchoolAdministration\Config\Gui\TableSource::read($this->dic, $form, ['csv', 'xlsx']);
        try {
            $subjects = $table !== null ? \SchoolAdministration\Modules\PromoRisk\Data\SubjectList::fromTable($table) : [];
        } catch (\Throwable) {
            $subjects = [];
        }
        if ($subjects === []) {
            $this->message('failure', $this->txt('pr_subjects_file_none'));
            return $this->subjectsPage();
        }
        $this->message('info', sprintf($this->txt('pr_subjects_file_taken'), count($subjects)));
        return $this->subjectsPage($subjects);
    }

    private function manageLink(): string
    {
        return '<p><a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'prTemplates')) . '">' . $this->e($this->txt('pr_tpl_manage')) . ' ›</a></p>';
    }

    private function save(): string
    {
        $entry = $this->entry();
        $form = $this->conferenceForm($entry);
        if (!$this->isPost()) {
            $this->redirect('prSetup');
        }
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->page($form);
        }
        $first = $entry->conferenceDate === null;
        $entry->conferenceDate = $this->dateOf($form, 'conference');
        $entry->letterDate = $this->dateOf($form, 'letter') ?? date('Y-m-d');
        if ($entry->subjects === []) {
            // the subjects of the class (user decision 2026-12-27); changeable in "Fächer"
            $entry->subjects = $this->classSubjects()->all();
        }
        $this->repo->save($entry);
        $title = trim((string) $form->getInput('title'));
        $hubEntry = $this->gui->getEntry();
        if ($title !== '' && $title !== $hubEntry->title) {
            $hubEntry->title = $title;
            (new EntryRepository($this->dic->database()))->update($hubEntry);
        }
        $this->message('success', $this->txt($first ? 'pr_created' : 'pr_saved'), true);
        // a new conference goes on: to its subjects if the class has none, else to the matrix
        $this->redirect(match (true) {
            !$first => 'prSetup',
            $entry->subjects === [] => 'prSubjects',
            default => 'prShow',
        });
    }

    /** Saves the subjects; with "Als Vorlage speichern" then asks for the name of the template. */
    private function saveSubjects(bool $asTemplate): string
    {
        $entry = $this->entry();
        $form = $this->subjectsForm($entry);
        if (!$this->isPost()) {
            $this->redirect('prSubjects');
        }
        $form->checkInput();
        $subjects = PrEntry::parseSubjects(implode("\n", (array) $form->getInput('subjects')));
        if ($subjects === []) {
            $form->setValuesByPost();
            $form->getItemByPostVar('subjects')->setAlert($this->txt('pr_subjects_none'));
            return $this->subjectsPage(null, $form);
        }
        $entry->subjects = $subjects;
        $this->repo->save($entry);
        if ($form->getItemByPostVar('for_class') !== null && (bool) $form->getInput('for_class')) {
            $this->classSubjects()->save($subjects);
        }
        if ($asTemplate) {
            $this->redirect('prTemplateNew');
        }
        $this->message('success', $this->txt('pr_subjects_saved'), true);
        $this->redirect('prShow');
    }

    /** An own template chosen: its subjects are filled in, saved only with "Speichern". */
    private function fromTemplate(): string
    {
        $body = $this->isPost() ? $this->dic->http()->request()->getParsedBody() : null;
        $id = is_array($body) && is_scalar($body[self::P_TEMPLATE] ?? null) ? (int) $body[self::P_TEMPLATE] : 0;
        $template = $this->templates()->forOwner($this->userId)[$id] ?? null;
        if ($template === null) {
            $this->redirect('prSubjects');
        }
        $this->message('info', $this->txt('pr_subjects_taken'));
        return $this->subjectsPage($template['subjects']);
    }

    private function newTemplateForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_save_own'));
        $form->setDescription($this->txt('pr_save_own_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prTemplateNewSave'));
        $name = new \ilTextInputGUI($this->txt('pr_tpl_name'), 'title');
        $name->setRequired(true);
        $name->setMaxLength(255);
        $name->setInfo($this->txt('pr_save_own_name_info'));
        $form->addItem($name);
        $form->addCommandButton('prTemplateNewSave', $this->dic->language()->txt('save'));
        $form->addCommandButton('prSubjects', $this->dic->language()->txt('cancel'));
        return $form;
    }

    /** Saves the subjects of this conference (only the subjects) under a name; the same name replaces it. */
    private function saveNewTemplate(): string
    {
        $entry = $this->entry();
        $form = $this->newTemplateForm();
        if (!$this->isPost() || !$form->checkInput() || $entry->subjects === []) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $name = trim((string) $form->getInput('title'));
        $this->templates()->save($this->userId, $name, '', $entry->subjects);
        $this->message('success', sprintf($this->txt('pr_saved_own'), Html::e($name)), true);
        $this->redirect('prSubjects');
    }

    private function dateOf(\ilPropertyFormGUI $form, string $postVar): ?string
    {
        $item = $form->getItemByPostVar($postVar);
        $date = $item instanceof \ilDateTimeInputGUI ? $item->getDate() : null;
        return $date !== null && !$date->isNull() ? $date->get(IL_CAL_DATE) : null;
    }

    // ---------------------------------------------------------------------
    // Meine Vorlagen
    // ---------------------------------------------------------------------

    private function ownTemplates(): string
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt('pr_tpl_back'), $this->ctrl->getLinkTarget($this->gui, 'prSubjects')));
        $html = $this->intro('pr_tpl_info');
        $records = [];
        foreach ($this->templates()->forOwner($this->userId) as $t) {
            $records[] = [
                'id' => (string) $t['id'],
                'data' => [
                    'title' => ListTable::text($t['title']),
                    'subjects' => ListTable::text(implode(', ', $t['subjects'])),
                ],
                'sort' => ['title' => $t['title']],
            ];
        }
        if ($records === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('pr_tpl_none')));
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_pr_own_templates', $this->txt('pr_tpl_title'), [
            'title' => $column->text($this->dic->language()->txt('title')),
            'subjects' => $column->text($this->txt('pr_subjects')),
        ], $records))
            ->withRowAction('rename', $this->txt('pr_tpl_rename'), $this->ctrl->getLinkTarget($this->gui, 'prTemplateRename'), self::NS_TEMPLATE)
            ->withRowAction('delete', $this->dic->language()->txt('delete'), $this->ctrl->getLinkTarget($this->gui, 'prTemplateConfirmDelete'), self::NS_TEMPLATE)
            ->render();
    }

    /** @return array{id: int, title: string, entry_title: string, subjects: list<string>} only one of the user's own */
    private function ownTemplate(): array
    {
        $id = ListTable::getRequestedId(self::NS_TEMPLATE);
        if ($id <= 0) {
            $query = $this->dic->http()->wrapper()->query();
            $id = $query->has(self::P_TEMPLATE) ? $query->retrieve(self::P_TEMPLATE, $this->dic->refinery()->kindlyTo()->int()) : 0;
        }
        $template = $this->templates()->forOwner($this->userId)[$id] ?? null;
        if ($template === null) {
            $this->redirect('prTemplates');
        }
        $this->ctrl->setParameter($this->gui, self::P_TEMPLATE, $template['id']);
        return $template;
    }

    private function renameForm(array $t): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_tpl_rename'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prTemplateRenameSave'));
        $title = new \ilTextInputGUI($this->txt('pr_tpl_name'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(255);
        $title->setValue($t['title']);
        $title->setInfo($this->txt('pr_tpl_name_info'));
        $form->addItem($title);
        $form->addCommandButton('prTemplateRenameSave', $this->dic->language()->txt('save'));
        $form->addCommandButton('prTemplates', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function rename(): string
    {
        $t = $this->ownTemplate();
        $form = $this->renameForm($t);
        if (!$this->isPost() || !$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $title = trim((string) $form->getInput('title'));
        foreach ($this->templates()->forOwner($this->userId) as $other) {
            if ($other['id'] !== $t['id'] && mb_strtolower($other['title']) === mb_strtolower($title)) {
                $form->getItemByPostVar('title')->setAlert($this->txt('pr_tpl_name_taken'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
        }
        $this->templates()->rename($t['id'], $title);
        $this->message('success', $this->txt('pr_tpl_renamed'), true);
        $this->redirect('prTemplates');
    }

    private function confirmDelete(): string
    {
        $t = $this->ownTemplate();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'prTemplateDelete'));
        $confirm->setHeaderText($this->txt('pr_tpl_confirm_delete'));
        $confirm->addItem('id', (string) $t['id'], $this->e($t['title']));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'prTemplateDelete');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'prTemplates');
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        if (!$this->isPost()) {
            $this->redirect('prTemplates');
        }
        $this->templates()->delete($this->ownTemplate()['id']);
        $this->message('success', $this->txt('pr_tpl_deleted'), true);
        $this->redirect('prTemplates');
    }
}
