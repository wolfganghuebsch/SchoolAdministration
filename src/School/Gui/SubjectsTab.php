<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\TableSource;
use SchoolAdministration\Modules\PromoRisk\Data\SubjectList;
use SchoolAdministration\School\ClassSubjects;
use SchoolAdministration\UI\CopyText;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * Tab "Fächer" of the object (user decision 2026-12-27: every class has its
 * own subjects, entered once before the modules): one field per subject
 * with + and −. Below, collapsed: take them from an
 * entry, another class or an own template, or from a file. Both only fill
 * the fields, saved with "Speichern".
 */
final class SubjectsTab extends ConfigTab
{
    private const POST_SOURCE = 'source';

    public function getId(): string
    {
        return 'subjects';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'take' => $this->take(),
            'upload' => $this->upload(),
            'template' => $this->template(),
            default => $this->page(),
        };
    }

    private function subjects(): ClassSubjects
    {
        return new ClassSubjects($this->dic->database(), $this->gui->getSchoolObjId());
    }

    /** @param list<string>|null $fill subjects to fill in, else the saved ones */
    private function page(?array $fill = null): string
    {
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_subjects_other');
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem($this->e($this->txt('sub_other')), $this->takeForm() . $this->fileBox());
        return Intro::html($this->plugin, 'sub_info') . $this->listForm($fill ?? $this->subjects()->all())->getHTML() . $accordion->getHTML();
    }

    /** @param list<string> $subjects */
    private function listForm(array $subjects): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('mng_tab_subjects'));
        $form->setFormAction($this->formAction('save'));
        $form->setShowTopButtons(false);
        $list = new \ilTextWizardInputGUI($this->txt('mng_tab_subjects'), 'subjects');
        $list->setMaxLength(100);
        $list->setAllowMove(true);
        $list->setInfo($this->txt('sub_list_info'));
        $list->setValues($subjects !== [] ? $subjects : ['']);
        $form->addItem($list);
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    /** An empty list is allowed: the class has no subjects then. */
    private function save(): never
    {
        if ($this->dic->http()->request()->getMethod() === 'POST') {
            $form = $this->listForm([]);
            $form->checkInput();
            $this->subjects()->save(array_map('strval', (array) $form->getInput('subjects')));
            $this->success('sub_saved');
        }
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // Take them from somewhere else
    // ---------------------------------------------------------------------

    /** '' if there are no subjects anywhere yet. */
    private function takeForm(): string
    {
        $options = [];
        foreach ($this->subjects()->sources((int) $this->dic->user()->getId()) as $key => $source) {
            $options[$key] = sprintf($this->txt('sub_from_' . $source['kind']), $source['title']);
        }
        if ($options === []) {
            return '';
        }
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('take'));
        $form->setShowTopButtons(false);
        $select = new \ilSelectInputGUI($this->txt('sub_from'), self::POST_SOURCE);
        $select->setOptions(Html::options($options));
        $form->addItem($select);
        $form->addCommandButton($this->cmd('take'), $this->txt('pr_own_template_take'));
        return $form->getHTML();
    }

    private function take(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $key = $post->has(self::POST_SOURCE) ? $post->retrieve(self::POST_SOURCE, $this->dic->refinery()->kindlyTo()->string()) : '';
        $source = $this->subjects()->sources((int) $this->dic->user()->getId())[$key] ?? null;
        if ($source === null) {
            $this->redirect('show');
        }
        return $this->filled($source['subjects']);
    }

    /** @param list<string> $subjects */
    private function filled(array $subjects): string
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', sprintf($this->txt('sub_filled'), count($subjects)));
        return $this->page($subjects);
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('upload'));
        $form->setShowTopButtons(false);
        TableSource::addTo($form, $this->plugin, 'subjects_file', $this->txt('pr_subjects_file_box'), $this->txt('pr_subjects_file_info'), ['csv', 'xlsx']);
        $form->addCommandButton($this->cmd('upload'), $this->txt('pr_own_template_take'));
        return $form;
    }

    private function fileBox(): string
    {
        $dir = $this->plugin->getDirectory() . '/resources/promorisk_subjects_prompt_';
        $file = $dir . ($this->dic->user()->getLanguage() === 'de' ? 'de' : 'en') . '.txt';
        $prompt = trim((string) @file_get_contents($file));
        return $this->uploadForm()->getHTML()
            . '<p>' . $this->render($this->ui->button()->standard($this->txt('pr_subjects_template'), $this->link('template'))) . '</p>'
            . '<p>' . $this->e($this->txt('pr_subjects_prompt_info')) . '</p>'
            . CopyText::html('xsa_subjects_prompt', $prompt, $this->txt('cfg_prompt_copy'), $this->txt('cfg_prompt_copied'), $this->txt('pr_subjects_prompt'));
    }

    /** The file is only read, never kept. */
    private function upload(): string
    {
        $form = $this->uploadForm();
        if ($this->dic->http()->request()->getMethod() !== 'POST' || !$form->checkInput()) {
            $this->redirect('show');
        }
        try {
            $table = TableSource::read($this->dic, $form, ['csv', 'xlsx']);
            $subjects = $table !== null ? SubjectList::fromTable($table) : [];
        } catch (\Throwable) {
            $subjects = [];
        }
        if ($subjects === []) {
            $this->failure($this->txt('pr_subjects_file_none'));
            return $this->page();
        }
        return $this->filled($subjects);
    }

    private function template(): never
    {
        $title = \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId());
        \ilUtil::deliverData(
            SubjectList::build($this->subjects()->all(), $this->txt('mng_tab_subjects')),
            trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $this->txt('pr_subjects_file_name') . ' ' . $title)) . '.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );
        exit;
    }
}
