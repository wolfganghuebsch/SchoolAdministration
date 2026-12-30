<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Letters\DateSwitch;
use SchoolAdministration\Letters\TemplateCleaner;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\Data\FieldAssignment;
use SchoolAdministration\Modules\Absent\Data\FormPackage;
use SchoolAdministration\Modules\Absent\Data\RevisionPackage;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\Stage;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\Absent\Procedure\FieldInfo;
use SchoolAdministration\Modules\Absent\Procedure\LetterDocument;
use SchoolAdministration\Modules\Absent\Procedure\SampleLetter;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Absentismus › Verfahrensschritte: per education programme
 * ("Bildungsgang", created in General › Bildungsgänge) two ordered stage
 * lists (minors, adults), per stage title, letter template, days until "next stage?" and
 * the assignment of the template's merge fields. The templates are only
 * read (field names and switches), never changed.
 */
final class FormsTab extends ConfigTab
{
    private const NS_FORM = 'xsa_absform';
    private const NS_STAGE = ['minor' => 'xsa_absstgm', 'adult' => 'xsa_absstga'];
    private const PARAM_FORM = 'abs_form';
    private const PARAM_STAGE = 'abs_stage';
    private const PARAM_GROUP = 'abs_group';

    public function getId(): string
    {
        return 'absforms';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'editForm' => $this->editForm(),
            'editStage' => $this->editStage(),
            'saveStage' => $this->saveStage(),
            'saveFields' => $this->saveFields(),
            'stageUp' => $this->moveStage(-1),
            'stageDown' => $this->moveStage(1),
            'confirmDeleteStage' => $this->confirmDeleteStage(),
            'deleteStage' => $this->deleteStage(),
            'export' => $this->export(),
            'import' => $this->importForm()->getHTML(),
            'doImport' => $this->doImport(),
            'pickStage' => $this->pickStage(),
            'savePickStage' => $this->savePickStage(),
            'refreshStage' => $this->refreshStage(),
            'previewStage' => $this->previewStage(),
            'reviseDownload' => $this->reviseDownload(),
            'reviseUpload' => $this->reviseForm()->getHTML(),
            'doReviseUpload' => $this->doReviseUpload(),
            'previewStageDocx' => $this->previewStage(true),
            default => $this->show(),
        };
    }

    private function profiles(): \SchoolAdministration\Modules\Absent\Data\ExportProfileRepository
    {
        return new \SchoolAdministration\Modules\Absent\Data\ExportProfileRepository($this->dic->database());
    }

    private function forms(): SchoolFormRepository
    {
        return new SchoolFormRepository($this->dic->database());
    }

    private function stages(): StageRepository
    {
        return new StageRepository($this->dic->database());
    }

    private function templates(): LetterTemplateRepository
    {
        return new LetterTemplateRepository($this->dic->database(), AbsentModule::ID);
    }

    // ------------------------------------------------------------------
    // school forms

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'abs_cfg_forms_info');
        $import = $this->ui->button()->standard($this->txt('abs_form_import'), $this->link('import'));
        $forms = $this->forms()->all();
        if ($forms === []) {
            // the programmes are created in General › Bildungsgänge
            $to = $this->ui->button()->standard($this->txt('cfg_tab_tracks'), $this->ctrl->getLinkTarget($this->gui, 'tracks_show'));
            return $html . $this->render($this->ui->messageBox()->info($this->txt('abs_forms_none_steps'))->withButtons([$to, $import]));
        }
        $records = [];
        foreach ($forms as $id => $title) {
            $records[] = [
                'id' => (string) $id,
                'data' => [
                    'title' => ListTable::text($title),
                    'minor' => ListTable::text((string) count($this->stages()->forForm($id, Stage::MINOR))),
                    'adult' => ListTable::text((string) count($this->stages()->forForm($id, Stage::ADULT))),
                ],
                'sort' => ['title' => $title],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . $this->render($import) . (new ListTable('xsa_abs_forms', $this->txt('abs_school_forms'), [
            'title' => $column->text($this->txt('abs_form_title')),
            'minor' => $column->text($this->txt('abs_stages_minor')),
            'adult' => $column->text($this->txt('abs_stages_adult')),
        ], $records))
            ->withRowAction('edit', $this->txt('abs_form_steps'), $this->link('editForm'), self::NS_FORM)
            ->withRowAction('export', $this->txt('abs_form_export'), $this->link('export'), self::NS_FORM)
            ->render();
    }

    // ------------------------------------------------------------------
    // export and import of a school form with its procedure steps

    /** ZIP with the steps, their field assignments and Word files (FormPackage). */
    private function export(): string
    {
        $formId = $this->requestedFormId();
        $title = $this->forms()->title($formId);
        if ($title === null) {
            $this->redirect('show');
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        $stages = [];
        foreach (Stage::GROUPS as $group) {
            foreach ($this->stages()->forForm($formId, $group) as $stage) {
                $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
                $stages[] = [
                    'group' => $group,
                    'position' => $stage->position,
                    'title' => $stage->title,
                    'next_days' => $stage->nextDays,
                    'salutation' => $stage->salutation,
                    'kind' => $stage->kind,
                    'contact_function' => $stage->contactFunction,
                    'fields' => array_map(static fn(FieldAssignment $a): string => $a->encode(), $this->stages()->fields($stage->id)),
                    'template' => $template !== null && $files->exists($template['rid'])
                        ? ['file_name' => $template['file_name'], 'bytes' => TemplateCleaner::clean($files->getContent($template['rid']))]
                        : null,
                ];
            }
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_exp');
        file_put_contents($tmp, FormPackage::build($title, $stages, $this->profiles()->get($this->forms()->profileId($formId))));
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', \ilFileUtils::getASCIIFilename($title)) . '_absentismus.zip';
        \ilFileDelivery::deliverFileAttached($tmp, $name, 'application/zip', true);
        exit;
    }

    /** ZIP with every step's Word file ("M1 - …docx") and the instructions for revising them. */
    private function reviseDownload(): string
    {
        $formId = $this->requestedFormId();
        $title = $this->forms()->title($formId);
        if ($title === null) {
            $this->redirect('show');
        }
        $files = [];
        foreach (Stage::GROUPS as $group) {
            foreach ($this->stages()->forForm($formId, $group) as $stage) {
                $template = $this->templateFile($stage);
                if ($template !== null) {
                    // never old mail merge values (real names) or author data in the ZIP
                    $files[RevisionPackage::fileName($group, $stage->position, $template[0])] = TemplateCleaner::clean($template[1]);
                }
            }
        }
        if ($files === []) {
            $this->failure($this->txt('abs_revise_none'), true);
            $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
            $this->redirect('editForm');
        }
        $language = $this->dic->user()->getLanguage() === 'de' ? 'de' : 'en';
        $instructions = (string) file_get_contents($this->plugin->getDirectory() . '/resources/absent_template_prompt_' . $language . '.txt');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_rev');
        file_put_contents($tmp, RevisionPackage::build($files, $instructions));
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', \ilFileUtils::getASCIIFilename($title)) . '_vorlagen.zip';
        \ilFileDelivery::deliverFileAttached($tmp, $name, 'application/zip', true);
        exit;
    }

    private function reviseForm(): \ilPropertyFormGUI
    {
        $formId = $this->requestedFormId();
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
        $this->backTo('editForm', 'abs_back_form');
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('abs_revise_upload'));
        $form->setDescription($this->txt('abs_revise_upload_info'));
        $form->setFormAction($this->formAction('doReviseUpload'));
        $file = new \ilFileInputGUI($this->txt('abs_revise_file'), 'package');
        $file->setSuffixes(['zip']);
        $file->setRequired(true);
        $form->addItem($file);
        $form->addCommandButton($this->cmd('doReviseUpload'), $this->txt('abs_revise_upload_button'));
        $form->addCommandButton($this->cmd('editForm'), $this->lng('cancel'));
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
        return $form;
    }

    /**
     * Puts every Word file of the revised ZIP into its step (found by the
     * name prefix): the step's template gets the new file (the link to an
     * ILIAS file is dropped), the field assignment stays, new fields get
     * the suggestion.
     */
    private function doReviseUpload(): string
    {
        $formId = $this->requestedFormId();
        if ($this->forms()->title($formId) === null) {
            $this->redirect('show');
        }
        $form = $this->reviseForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        $path = '';
        foreach ($upload->getResults() as $result) {
            if ($result->isOK()) {
                $path = $result->getPath();
                break;
            }
        }
        try {
            $package = RevisionPackage::read($path !== '' ? (string) file_get_contents($path) : '');
        } catch (\Throwable) {
            $this->failure($this->txt('abs_revise_invalid'));
            return $form->getHTML();
        }
        $irss = $this->dic->resourceStorage();
        $files = new ResourceFiles($irss);
        $done = [];
        $ignored = $package['ignored'];
        foreach ($package['files'] as $file) {
            $stage = null;
            foreach ($this->stages()->forForm($formId, $file['group']) as $s) {
                if ($s->position === $file['position']) {
                    $stage = $s;
                }
            }
            if ($stage === null) {
                $ignored[] = $file['name'];
                continue;
            }
            $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
            $fileName = $template !== null ? (string) $template['file_name'] : preg_replace('/^[MV]\d+\s*-\s*/iu', '', $file['name']);
            $rid = $irss->manage()->stream(
                \ILIAS\Filesystem\Stream\Streams::ofString(TemplateCleaner::clean($file['bytes'])),
                new \SchoolAdministration\Config\ConfigStakeholder(),
                $fileName
            )->serialize();
            if ($template !== null) {
                $this->templates()->replaceFile((int) $template['id'], $rid, $fileName, 0);
                $this->templates()->unlinkSource((int) $template['id']);
                if ($files->exists((string) $template['rid'])) {
                    $files->remove((string) $template['rid']);
                }
            } else {
                $title = sprintf($this->txt('abs_stage_file_title'), (string) $this->forms()->title($formId), $stage->title);
                $id = $this->templates()->add($title, $rid, $fileName, $this->dic->user()->getId());
                $this->stages()->save($stage->withTemplate($id));
            }
            $done[] = sprintf($this->txt('abs_stage_heading_' . $stage->group), $stage->position, $stage->title);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
        if ($done === []) {
            $this->failure($this->txt('abs_revise_nothing'));
            return $form->getHTML();
        }
        $text = sprintf($this->txt('abs_revise_done'), count($done), Html::e(implode('; ', $done)));
        if ($ignored !== []) {
            $text .= ' ' . sprintf($this->txt('abs_revise_ignored'), Html::e(implode(', ', $ignored)));
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $text, true);
        $this->redirect('editForm');
    }

    private function importForm(): \ilPropertyFormGUI
    {
        $this->backTo('show', 'abs_back_forms');
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('abs_form_import'));
        $form->setDescription($this->txt('abs_form_import_info'));
        $form->setFormAction($this->formAction('doImport'));
        $file = new \ilFileInputGUI($this->txt('abs_form_import_file'), 'package');
        $file->setSuffixes(['zip']);
        $file->setRequired(true);
        $form->addItem($file);
        $form->addCommandButton($this->cmd('doImport'), $this->txt('abs_form_import_button'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /** Creates a NEW school form from an export file; nothing existing is changed. */
    private function doImport(): string
    {
        $form = $this->importForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        $path = '';
        foreach ($upload->getResults() as $result) {
            if ($result->isOK()) {
                $path = $result->getPath();
                break;
            }
        }
        try {
            $package = FormPackage::read($path !== '' ? (string) file_get_contents($path) : '');
        } catch (\Throwable $e) {
            $this->failure($this->txt('abs_form_import_invalid'));
            return $form->getHTML();
        }
        $title = FormPackage::freeTitle($package['title'], array_values($this->forms()->all()));
        $formId = $this->forms()->save(0, $title);
        if ($package['profile'] !== null) {
            // the export template comes along as a new one
            $profile = $package['profile'];
            $profile->title = FormPackage::freeTitle($profile->title, $this->profiles()->titles());
            $this->forms()->setProfile($formId, $this->profiles()->save($profile, $this->dic->user()->getId()));
        }
        $irss = $this->dic->resourceStorage();
        $userId = $this->dic->user()->getId();
        foreach ($package['stages'] as $s) {
            $templateId = 0;
            if ($s['template'] !== null) {
                $rid = $irss->manage()->stream(
                    \ILIAS\Filesystem\Stream\Streams::ofString($s['template']['bytes']),
                    new \SchoolAdministration\Config\ConfigStakeholder(),
                    $s['template']['file_name']
                )->serialize();
                $templateId = $this->templates()->add(
                    sprintf($this->txt('abs_stage_file_title'), $title, $s['title']),
                    $rid,
                    $s['template']['file_name'],
                    $userId
                );
            }
            // positions are numbered 1…n per list in the order of the file
            $id = $this->stages()->save(new Stage(0, $formId, $s['group'], 0, $s['title'], $templateId, $s['next_days'], $s['salutation'], $s['kind'] ?? Stage::KIND_LETTER, $s['contact_function'] ?? ''));
            $this->stages()->saveFields($id, array_map(static fn(string $e): FieldAssignment => FieldAssignment::decode($e), $s['fields']));
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('abs_form_imported'), Html::e($title), count($package['stages'])), true);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
        $this->redirect('editForm');
    }

    private function requestedFormId(): int
    {
        $id = ListTable::getRequestedId(self::NS_FORM);
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM_FORM);
        return $this->forms()->title($id) !== null ? $id : 0;
    }

    /** The steps of one programme (name and format: General › Bildungsgänge). */
    private function editForm(): string
    {
        $formId = $this->requestedFormId();
        if ($formId === 0) {
            $this->redirect('show');
        }
        $this->backTo('show', 'abs_back_forms');
        // revise all Word files at once outside the plugin (e.g. with Claude)
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('abs_revise_download'), $this->link('reviseDownload')));
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('abs_revise_upload'), $this->link('reviseUpload')));
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
        $html = '<h2>' . $this->e(sprintf($this->txt('abs_form_steps_title'), (string) $this->forms()->title($formId))) . '</h2>';
        foreach (Stage::GROUPS as $group) {
            $html .= $this->stageList($formId, $group);
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // stages

    private function stageList(int $formId, string $group): string
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $formId);
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, $group);
        $add = $this->ui->button()->standard($this->txt('abs_stage_add_' . $group), $this->link('editStage'));
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, null);
        $heading = '<h3>' . $this->e($this->txt('abs_stages_' . $group)) . '</h3>';
        $stages = $this->stages()->forForm($formId, $group);
        if ($stages === []) {
            $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
            return $heading . $this->render($this->ui->messageBox()->info($this->txt('abs_stages_none'))->withButtons([$add]));
        }
        $templates = [];
        foreach ($this->templates()->getAll() as $t) {
            $templates[$t['id']] = $t['title'];
        }
        $records = [];
        $last = count($stages) - 1;
        foreach ($stages as $i => $stage) {
            $disabled = [];
            if ($i === 0) {
                $disabled[] = 'up';
            }
            if ($i === $last) {
                $disabled[] = 'down';
            }
            $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
            $edit = $this->link('editStage');
            $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, null);
            $records[] = [
                'id' => (string) $stage->id,
                'data' => [
                    'position' => ListTable::text((string) ($i + 1)),
                    'title' => ListTable::text($stage->title),
                    'kind' => ListTable::text($this->txt('abs_kind_' . $stage->kind)
                        . ($stage->kind === Stage::KIND_CONTACT && $stage->contactFunction !== '' ? ': ' . $stage->contactFunction : '')),
                    // "Vorlage hochladen" right in the cell, not only behind the arrow
                    'template' => $this->ui->link()->standard(!$stage->isLetter() ? '–' : ($stage->templateId > 0
                        ? Html::e($templates[$stage->templateId] ?? $this->txt('abs_template_missing'))
                        : $this->txt('abs_template_upload')), $edit),
                    'days' => ListTable::text((string) ($stage->nextDays > 0 ? $stage->nextDays : (new AbsentSettings())->nextDays())),
                    'fields' => ListTable::text(!$stage->isLetter() ? '–' : $this->txt($this->stages()->fields($stage->id) !== [] ? 'abs_fields_saved' : 'abs_fields_open')),
                ],
                'sort' => ['position' => sprintf('%03d', $i)],
                'disabled' => $disabled,
            ];
        }
        $column = $this->ui->table()->column();
        $ns = self::NS_STAGE[$group];
        $html = $heading . $this->render($add) . (new ListTable('xsa_abs_stages_' . $group, $this->txt('abs_stages_' . $group), [
            'position' => $column->text($this->txt('abs_stage_position')),
            'title' => $column->text($this->txt('abs_stage_title')),
            'kind' => $column->text($this->txt('abs_stage_kind')),
            'template' => $column->link($this->txt('abs_stage_template')),
            'days' => $column->text($this->txt('abs_stage_next_days')),
            'fields' => $column->text($this->txt('abs_stage_fields')),
        ], $records))
            ->withRowAction('edit', $this->lng('edit'), $this->link('editStage'), $ns)
            ->withRowAction('up', $this->txt('abs_stage_up'), $this->link('stageUp'), $ns)
            ->withRowAction('down', $this->txt('abs_stage_down'), $this->link('stageDown'), $ns)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDeleteStage'), $ns)
            ->render();
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
        return $html;
    }

    private function requestedStage(): ?Stage
    {
        $id = 0;
        foreach (self::NS_STAGE as $ns) {
            $id = $id > 0 ? $id : ListTable::getRequestedId($ns);
        }
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM_STAGE);
        return $id > 0 ? $this->stages()->get($id) : null;
    }

    /** The stage to edit, or a new one of the requested form and group; null if neither fits. */
    private function stageOrNew(): ?Stage
    {
        $stage = $this->requestedStage();
        if ($stage !== null) {
            return $stage;
        }
        $formId = $this->requestedFormId();
        $group = $this->queryString(self::PARAM_GROUP);
        return $formId > 0 && in_array($group, Stage::GROUPS, true)
            ? new Stage(0, $formId, $group, count($this->stages()->forForm($formId, $group)) + 1, '')
            : null;
    }

    /** @return list<string> functions a contact step can name */
    private function contactFunctions(Stage $stage): array
    {
        $roles = array_column((new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database()))->contacts(), 'role');
        return [...array_map('trim', $roles), $stage->contactFunction];
    }

    private function stageForm(Stage $stage): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $options = ['0' => $this->txt('abs_template_none')];
        foreach ($this->templates()->getAll() as $t) {
            $options[(string) $t['id']] = Html::e($t['title']);
        }
        $this->stageParameters($stage);
        $action = $this->formAction('saveStage');
        $this->stageParameters(null);
        // a contact step names a function (e.g. "Schulsozialarbeit") or lets the teacher choose any contact person
        $functions = ['' => $this->txt('abs_stage_function_any')];
        foreach ((new \SchoolAdministration\Modules\Absent\Data\ContactRepository($this->dic->database()))->contacts() as $c) {
            if (trim($c['role']) !== '') {
                $functions[Html::key(trim($c['role']))] = Html::e(trim($c['role']));
            }
        }
        if ($stage->contactFunction !== '' && !isset($functions[Html::key($stage->contactFunction)])) {
            $functions[Html::key($stage->contactFunction)] = Html::e($stage->contactFunction);
        }
        $kinds = [
            Stage::KIND_LETTER => $field->group([
                'template' => $field->select($this->txt('abs_stage_template'), $options, $this->txt('abs_stage_template_info'))
                    ->withRequired(true)->withValue(isset($options[(string) $stage->templateId]) ? (string) $stage->templateId : '0'),
                'file' => $field->file(new \ilSchoolAdministrationUploadHandlerGUI(), $this->txt('abs_stage_file'), $this->txt('abs_stage_file_info'))
                    ->withAcceptedMimeTypes(LetterTemplateRepository::MIME_TYPES)
                    ->withMaxFiles(1),
                'salutation' => $this->salutationInput($stage),
            ], $this->txt('abs_kind_letter'), $this->txt('abs_kind_letter_info')),
            Stage::KIND_CONTACT => $field->group([
                'function' => $field->select($this->txt('abs_stage_function'), $functions, $this->txt('abs_stage_function_info'))
                    ->withValue($stage->contactFunction !== '' ? Html::key($stage->contactFunction) : null),
            ], $this->txt('abs_kind_contact'), $this->txt('abs_kind_contact_info')),
            Stage::KIND_TALK => $field->group([], $this->txt('abs_kind_talk'), $this->txt('abs_kind_talk_info')),
            Stage::KIND_CUSTOM => $field->group([], $this->txt('abs_kind_custom'), $this->txt('abs_kind_custom_info')),
        ];
        return $this->ui->input()->container()->form()->standard($action, [
            'stage' => $field->section([
                'title' => $field->text($this->txt('abs_stage_title'), $this->txt('abs_stage_title_info'))->withRequired(true)
                    ->withMaxLength(255)->withValue($stage->title),
                'kind' => $field->switchableGroup($kinds, $this->txt('abs_stage_kind'), $this->txt('abs_stage_kind_info'))
                    ->withRequired(true)->withValue($stage->kind),
                'days' => $field->numeric($this->txt('abs_stage_next_days'), $this->txt('abs_stage_next_days_info'))
                    ->withValue($stage->nextDays > 0 ? $stage->nextDays : null),
            ], sprintf(
                $this->txt('abs_stage_heading_' . $stage->group),
                $stage->position,
                Html::e((string) $this->forms()->title($stage->formId))
            )),
        ]);
    }

    /** "Lehrkraft wählt" / "immer Familie" (minors only) / "immer neutral". */
    private function salutationInput(Stage $stage): \ILIAS\UI\Component\Input\Field\Radio
    {
        $radio = $this->ui->input()->field()->radio($this->txt('abs_stage_salutation'), $this->txt('abs_stage_salutation_info'));
        foreach (Stage::SALUTATIONS as $mode) {
            if ($mode !== Stage::SAL_FAMILY || $stage->group === Stage::MINOR) {
                $radio = $radio->withOption($mode, $this->txt('abs_stage_salutation_' . $mode));
            }
        }
        $value = $stage->salutation === Stage::SAL_FAMILY && $stage->group !== Stage::MINOR ? Stage::SAL_CHOOSE : $stage->salutation;
        return $radio->withValue(in_array($value, Stage::SALUTATIONS, true) ? $value : Stage::SAL_CHOOSE);
    }

    private function stageParameters(?Stage $stage): void
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage !== null && $stage->id > 0 ? $stage->id : null);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $stage?->formId);
        $this->ctrl->setParameter($this->gui, self::PARAM_GROUP, $stage !== null && $stage->id === 0 ? $stage->group : null);
    }

    private function editStage(
        ?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null,
        ?\ILIAS\UI\Component\Input\Container\Form\Standard $fields = null
    ): string {
        $stage = $this->stageOrNew();
        if ($stage === null) {
            $this->redirect('show');
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $stage->formId);
        $this->backTo('editForm', 'abs_back_stages');
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
        $html = $this->render($form ?? $this->stageForm($stage));
        if ($stage->id === 0 || !$stage->isLetter()) {
            return $html;
        }
        return $html . $this->templateBox($stage) . $this->fieldsPart($stage, $fields);
    }

    // ------------------------------------------------------------------
    // Word file of the step from ILIAS

    /** Where the step's Word file comes from, with "Datei aus ILIAS wählen" and "Aktualisieren". */
    private function templateBox(Stage $stage): string
    {
        $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
        $this->stageParameters($stage);
        $pick = $this->ui->button()->standard($this->txt('abs_stage_pick'), $this->link('pickStage'));
        $refresh = $this->ui->button()->standard($this->txt('cfg_templates_refresh'), $this->link('refreshStage'));
        $this->stageParameters(null);
        if ($template === null || $template['src_ref_id'] <= 0) {
            $text = $template === null ? $this->txt('abs_fields_no_template') : sprintf($this->txt('abs_stage_template_upload'), Html::e($template['title']));
            return $this->render($this->ui->messageBox()->info($text)->withButtons([$pick]));
        }
        $version = (new \SchoolAdministration\Config\IliasTemplateSource($this->dic))->currentVersion($template['src_ref_id']);
        $text = sprintf($this->txt('abs_stage_template_ilias'), Html::e(\ilObject::_lookupTitle(\ilObject::_lookupObjId($template['src_ref_id']))))
            . ' ' . $this->txt($version === null ? 'cfg_templates_source_gone'
                : ($version > $template['src_version'] ? 'cfg_templates_source_newer' : 'cfg_templates_source_current')) . '.';
        return $this->render($this->ui->messageBox()->info($text)->withButtons([$refresh, $pick]));
    }

    private function pickForm(Stage $stage): \ilPropertyFormGUI
    {
        $this->stageParameters($stage);
        $action = $this->formAction('savePickStage');
        $this->stageParameters(null);
        $form = \SchoolAdministration\Config\Gui\IliasFilePicker::form($this->plugin, $action, $this->txt('abs_stage_pick'), $this->txt('abs_stage_pick_info'));
        $form->addCommandButton($this->cmd('savePickStage'), $this->txt('cfg_templates_pick_save'));
        $form->addCommandButton($this->cmd('editStage'), $this->lng('cancel'));
        return $form;
    }

    private function pickStage(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $this->stageParameters($stage);
        $this->backTo('editStage', 'abs_back_stage');
        $this->stageParameters(null);
        return $this->pickForm($stage)->getHTML();
    }

    private function savePickStage(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $form = $this->pickForm($stage);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $refId = \SchoolAdministration\Config\Gui\IliasFilePicker::selectedRefId($form);
        try {
            $copy = (new \SchoolAdministration\Config\IliasTemplateSource($this->dic))->copy($refId);
            if (strtolower(pathinfo($copy['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
                (new ResourceFiles($this->dic->resourceStorage()))->remove($copy['rid']);
                throw new \InvalidArgumentException('docx only');
            }
        } catch (\Throwable $e) {
            $this->failure($this->txt('abs_stage_file_invalid'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $title = sprintf($this->txt('abs_stage_file_title'), (string) $this->forms()->title($stage->formId), $stage->title);
        $templateId = $this->templates()->add($title, $copy['rid'], $copy['file_name'], $this->dic->user()->getId(), $refId, $copy['version']);
        $this->stages()->save($stage->withTemplate($templateId));
        // other template, other merge fields: the assignment starts again with the suggestion
        $this->stages()->saveFields($stage->id, []);
        $this->success('abs_stage_picked');
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $this->redirect('editStage');
    }

    /** Copies the current version of the ILIAS file; the field assignment stays for all fields still there. */
    private function refreshStage(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
        if ($template !== null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                ...\SchoolAdministration\Config\Gui\LetterTemplatesTab::refreshTemplate($this->dic, $this->plugin, $this->templates(), $template)
            );
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $this->redirect('editStage');
    }

    private function saveStage(): string
    {
        $stage = $this->stageOrNew();
        if ($stage === null) {
            $this->redirect('show');
        }
        $form = $this->stageForm($stage);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->editStage($form);
        }
        $d = $data['stage'];
        // switchable group: [kind, values of its inputs]
        $kind = in_array($d['kind'][0] ?? '', Stage::KINDS, true) ? (string) $d['kind'][0] : Stage::KIND_LETTER;
        $k = is_array($d['kind'][1] ?? null) ? $d['kind'][1] : [];
        $templateId = $kind === Stage::KIND_LETTER ? (int) ($k['template'] ?? 0) : 0;
        // a Word file uploaded here becomes a letter template and is used by this step
        $rid = $kind === Stage::KIND_LETTER ? (string) (array_values((array) ($k['file'] ?? []))[0] ?? '') : '';
        if ($rid !== '') {
            $files = new \SchoolAdministration\Config\ResourceFiles($this->dic->resourceStorage());
            $fileName = $files->exists($rid) ? $files->getFileName($rid) : '';
            if ($fileName === '' || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'docx') {
                $files->remove($rid);
                $this->failure($this->txt('abs_stage_file_invalid'));
                return $this->editStage($this->stageForm($stage));
            }
            $title = sprintf($this->txt('abs_stage_file_title'), (string) $this->forms()->title($stage->formId), trim((string) $d['title']));
            $templateId = $this->templates()->add($title, $rid, $fileName, $this->dic->user()->getId());
        }
        $id = $this->stages()->save(new Stage(
            $stage->id,
            $stage->formId,
            $stage->group,
            $stage->position,
            (string) $d['title'],
            $templateId,
            max(0, (int) ($d['days'] ?? 0)),
            in_array($k['salutation'] ?? '', Stage::SALUTATIONS, true) ? (string) $k['salutation'] : ($stage->salutation ?: Stage::SAL_CHOOSE),
            $kind,
            $kind === Stage::KIND_CONTACT ? trim(Html::unkey((string) ($k['function'] ?? ''), $this->contactFunctions($stage))) : ''
        ));
        if ($stage->id > 0 && $templateId !== $stage->templateId) {
            // other template, other merge fields: the assignment starts again with the suggestion
            $this->stages()->saveFields($id, []);
        }
        $this->success('cfg_saved');
        $this->stageParameters(null);
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $id);
        $this->redirect('editStage');
    }

    // ------------------------------------------------------------------
    // field assignment

    /**
     * Merge fields of the stage's template (read only).
     *
     * @return array{0: list<array{name: string, instruction: string, hasResult: bool}>, 1: ?string} fields, message key if none can be read
     */
    private function templateFields(Stage $stage): array
    {
        // every step has its own template; there is no default
        $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
        if ($template === null) {
            return [[], 'abs_fields_no_template'];
        }
        if (strtolower(pathinfo($template['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
            return [[], 'abs_fields_only_docx'];
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        if (!$files->exists($template['rid'])) {
            return [[], 'abs_fields_no_template'];
        }
        $fields = TemplateFieldScanner::scan($files->getContent($template['rid']));
        return [$fields, $fields === [] ? 'abs_fields_none' : null];
    }

    /**
     * What may fill a field, in plain words and sorted by the part of the
     * letter: "Empfänger: Name in der Anschrift", "Brief: Briefdatum" …
     *
     * @return array<string, string> option value => label
     */
    private function assignmentOptions(Stage $stage, string $fieldName): array
    {
        $all = [new FieldAssignment(FieldAssignment::LETTER_DATE)];
        foreach ($this->stages()->forForm($stage->formId, $stage->group) as $earlier) {
            if ($earlier->position >= $stage->position) {
                break;
            }
            $all[] = new FieldAssignment(FieldAssignment::STAGE_DATE, (string) $earlier->position);
        }
        foreach (FieldAssignment::SPECIALS as $special) {
            $all[] = new FieldAssignment(FieldAssignment::SPECIAL, $special);
        }
        foreach (FieldAssignment::INPUTS as $input) {
            $all[] = new FieldAssignment(FieldAssignment::INPUT, $input);
        }
        foreach (TextBlocks::KEYS as $key) {
            // gender words are offered as automatic fields, mails are not for letters
            if (!str_starts_with($key, 'mail_') && !str_starts_with($key, 'g_')) {
                $all[] = new FieldAssignment(FieldAssignment::TEXT_BLOCK, $key);
            }
        }
        $all[] = new FieldAssignment(FieldAssignment::COLUMN, $fieldName);
        $txt = fn(string $k): string => $this->txt($k);
        $options = [];
        foreach (FieldInfo::GROUPS as $group) {
            foreach ($all as $a) {
                if (FieldInfo::group($a) === $group) {
                    $options[$a->encode()] = $this->txt('abs_grp_' . $group) . ': ' . FieldInfo::label($a, $txt);
                }
            }
        }
        $options[FieldAssignment::NONE . ':'] = $this->txt('abs_fi_none');
        return $options;
    }

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @return array{0: \ILIAS\UI\Component\Input\Container\Form\Standard, 1: array<string, string>, 2: list<string>} form, input key => field name, values of the options
     */
    private function fieldsForm(Stage $stage, array $fields): array
    {
        $saved = $this->stages()->fields($stage->id);
        $suggested = FieldAssignment::suggest($fields, $stage->position);
        $hints = [];
        foreach (FieldAssignment::hints($fields, $saved + $suggested) as $hint) {
            $hints[$hint['field']][] = $this->txt($hint['key']);
        }
        $field = $this->ui->input()->field();
        $inputs = [];
        $names = [];
        $values = [];
        $instructions = [];
        // value of every field in the invented example, shown under the field
        $example = [];
        foreach ($this->sampleRows($stage, $fields) as $row) {
            $example[$row['name']] = $row['value'];
        }
        foreach ($fields as $f) {
            $instructions[$f['name']] ??= $f['instruction'];
        }
        $i = 0;
        foreach ($instructions as $name => $instruction) {
            $options = $this->assignmentOptions($stage, $name);
            $current = ($saved[$name] ?? $suggested[$name] ?? new FieldAssignment(FieldAssignment::NONE))->encode();
            if (!isset($options[$current])) {
                $options[$current] = sprintf($this->txt('abs_assign_column'), FieldAssignment::decode($current)->param);
            }
            array_push($values, ...array_map('strval', array_keys($options)));
            $byline = [sprintf($this->txt('abs_fi_example'), ($example[$name] ?? '') !== '' ? Html::e($example[$name]) : '–')];
            if (DateSwitch::hasSwitch($instruction)) {
                $byline[] = sprintf($this->txt('abs_field_date_format'), Html::e(DateSwitch::picture($instruction)));
            }
            array_push($byline, ...($hints[$name] ?? []));
            if ($saved !== [] && !isset($saved[$name])) {
                // e.g. after "Aktualisieren": a field the saved assignment does not know yet
                $byline[] = $this->txt('abs_hint_new_field');
            }
            $key = 'f' . $i++;
            $names[$key] = $name;
            // one section per part of the letter, by the current assignment
            $inputs[FieldInfo::group(FieldAssignment::decode($current))][$key] = $field
                ->select(sprintf($this->txt('abs_fi_word_field'), Html::e($name)), array_combine(array_map(Html::key(...), array_map('strval', array_keys($options))), Html::options(array_values($options))), implode(' · ', $byline))
                ->withRequired(true)
                ->withValue(Html::key($current));
        }
        $this->stageParameters($stage);
        $action = $this->formAction('saveFields');
        $this->stageParameters(null);
        $sections = [];
        foreach (FieldInfo::GROUPS as $group) {
            if (isset($inputs[$group])) {
                $sections['g_' . $group] = $field->section($inputs[$group], $this->txt('abs_grp_' . $group));
            }
        }
        $form = $this->ui->input()->container()->form()->standard($action, $sections);
        return [$form, $names, array_values(array_unique($values))];
    }

    private function fieldsPart(Stage $stage, ?\ILIAS\UI\Component\Input\Container\Form\Standard $form): string
    {
        [$fields, $message] = $this->templateFields($stage);
        $html = '<h3>' . $this->e($this->txt('abs_fields_heading')) . '</h3>';
        if ($message !== null) {
            return $html . $this->info($this->txt($message));
        }
        $notes = '';
        if ($this->stages()->fields($stage->id) === []) {
            $notes .= $this->info($this->txt('abs_fields_suggested'));
        }
        $general = array_filter(
            FieldAssignment::hints($fields, $this->stages()->fields($stage->id) + FieldAssignment::suggest($fields, $stage->position)),
            static fn(array $h): bool => $h['field'] === ''
        );
        foreach ($general as $hint) {
            $notes .= $this->info($this->txt($hint['key']));
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $preview = $this->ui->button()->standard($this->txt('abs_preview_button'), $this->link('previewStage'));
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, null);
        return $html . Intro::html($this->plugin, 'abs_fields_info') . $notes
            . '<p>' . $this->render($preview) . '</p>'
            . $this->render($form ?? $this->fieldsForm($stage, $fields)[0]);
    }

    /**
     * The step's letter filled with an invented example (never real
     * student data): highlighted values with their source, or as Word file.
     */
    private function previewStage(bool $docx = false): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $this->backTo('editStage', 'abs_back_stage');
        $template = $this->templateFile($stage);
        if ($template === null) {
            return $this->info($this->txt('abs_fields_no_template'));
        }
        $rows = $this->sampleRows($stage, TemplateFieldScanner::scan($template[1]));
        if ($docx) {
            \ilUtil::deliverData(
                LetterDocument::docx($template[1], $template[0], $rows),
                \ilFileUtils::getASCIIFilename($this->txt('abs_preview') . '_' . $stage->title) . '.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            );
            exit;
        }
        $download = $this->ui->button()->standard($this->txt('abs_preview_docx'), $this->link('previewStageDocx'));
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, null);
        $who = $stage->group === Stage::ADULT ? 'student' : ($stage->fixedSalutation() === 'family' ? 'both' : 'p1');
        $txt = fn(string $k): string => $this->txt($k);
        try {
            $html = FieldInfo::frame(LetterDocument::preview(
                $template[1],
                $template[0],
                $rows,
                static fn(int $i, string $value): string => isset($rows[$i]) ? FieldInfo::mark($rows[$i], $value, $who, $txt) : $value
            ));
        } catch (\Throwable) {
            $html = $this->info($this->txt('abs_preview_failed'));
        }
        return '<h3>' . $this->e(sprintf($this->txt('abs_stage_heading_' . $stage->group), $stage->position, $stage->title)) . '</h3>'
            . Intro::html($this->plugin, 'abs_preview_admin_info') . $html . '<p>' . $this->render($download) . '</p>';
    }

    /**
     * @param list<array{name: string, instruction: string, hasResult: bool}> $fields
     * @return list<array{name: string, key: string, value: string, computed: string, assignment: FieldAssignment, corrected: bool}>
     */
    private function sampleRows(Stage $stage, array $fields): array
    {
        $blocks = new TextBlocks($this->dic->database(), $this->plugin);
        return SampleLetter::rows(
            $stage,
            $fields,
            $this->stages()->fields($stage->id) + FieldAssignment::suggest($fields, $stage->position),
            static fn(string $key): string => $blocks->get($key),
            $this->txt('abs_sample_class'),
            $this->txt('abs_sample_teacher')
        );
    }

    /** @return array{0: string, 1: string}|null file name and bytes of the step's Word template */
    private function templateFile(Stage $stage): ?array
    {
        $template = $stage->templateId > 0 ? $this->templates()->get($stage->templateId) : null;
        if ($template === null || strtolower(pathinfo((string) $template['file_name'], PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        return $files->exists($template['rid']) ? [(string) $template['file_name'], $files->getContent($template['rid'])] : null;
    }

    private function saveFields(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        [$fields] = $this->templateFields($stage);
        [$form, $names, $values] = $this->fieldsForm($stage, $fields);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->editStage(null, $form);
        }
        $flat = array_merge(...array_values(array_filter($data, 'is_array')));
        $assignment = [];
        foreach ($names as $key => $name) {
            $assignment[$name] = FieldAssignment::decode(Html::unkey((string) ($flat[$key] ?? ''), $values));
        }
        $this->stages()->saveFields($stage->id, $assignment);
        $this->success('cfg_saved');
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $this->redirect('editStage');
    }

    private function moveStage(int $direction): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $this->stages()->move($stage->id, $direction);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $stage->formId);
        $this->redirect('editForm');
    }

    private function confirmDeleteStage(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        // both parameters: "Delete" needs the stage, "Cancel" goes back to the school form
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, $stage->id);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $stage->formId);
        $confirm->setFormAction($this->formAction('deleteStage'));
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, null);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, null);
        $confirm->setHeaderText($this->txt('abs_stage_confirm_delete'));
        $confirm->addItem('id', (string) $stage->id, Html::e($stage->title));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('deleteStage'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('editForm'));
        return $confirm->getHTML();
    }

    private function deleteStage(): string
    {
        $stage = $this->requestedStage();
        if ($stage === null) {
            $this->redirect('show');
        }
        $this->stages()->delete($stage->id);
        $this->success('abs_deleted');
        $this->ctrl->setParameter($this->gui, self::PARAM_STAGE, null);
        $this->ctrl->setParameter($this->gui, self::PARAM_FORM, $stage->formId);
        $this->redirect('editForm');
    }

    /** Back link above a sub page (toolbar button, like core). */
    private function backTo(string $action, string $langKey): void
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt($langKey), $this->link($action)));
    }
}
