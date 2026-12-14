<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Import\TableReader;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\HeaderCheck;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingPattern;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\MappingPatternRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PatternColumns;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapping;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;
use SchoolAdministration\UI\ListTable;

/**
 * Module sub tab "Field mappings": the school-wide field mapping patterns
 * suggested to all teachers; one may be the default. The administration
 * creates and edits patterns here: column names typed in or read from a
 * sample file, then one field of the module's default letter template per
 * column (like the field mapping of an entry). Deleting a pattern does not
 * change any entry: entries keep their own saved mapping.
 */
final class PatternsTab extends ConfigTab
{
    private const PARAM_ID = 'pattern_id';
    /** Namespace of the table's row action parameters. */
    private const NS = 'xsa_pat';
    private const POST_COLUMNS = 'xsa_columns';
    private const POST_COLUMN = 'xsa_col_';
    private const POST_GROUP = 'xsa_group';
    private const POST_TITLE = 'xsa_title';
    private const SAMPLE_SUFFIXES = ['csv', 'txt', 'xlsx', 'xls', 'ods'];

    public function getId(): string
    {
        return 'patterns';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'add' => $this->columnsForm()->getHTML(),
            'columns' => $this->readColumns(),
            'edit' => $this->edit(),
            'save' => $this->save(),
            'setDefault' => $this->setDefault(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function show(): string
    {
        $html = '<p>' . $this->e($this->txt('cfg_patterns_info')) . '</p>';
        $add = $this->ui->button()->standard($this->txt('cfg_patterns_add'), $this->link('add'));
        $patterns = $this->repo()->getSchool();
        if ($patterns === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('cfg_patterns_none'))->withButtons([$add]));
        }
        $records = [];
        foreach ($patterns as $p) {
            $owner = $p->owner > 0 ? \ilObjUser::_lookupFullname($p->owner) : '';
            $columns = implode(', ', PatternColumns::of($p->map));
            $records[] = [
                'id' => (string) $p->id,
                'data' => [
                    'title' => ListTable::text($p->title),
                    'default' => ListTable::text($p->isDefault ? '✓' : ''),
                    'columns' => ListTable::text(mb_strimwidth($columns, 0, 80, '…')),
                    'owner' => ListTable::text($owner !== '' ? $owner : '–'),
                ],
                'sort' => ['title' => $p->title, 'default' => $p->isDefault ? '0' : '1', 'owner' => $owner],
                'disabled' => $p->isDefault ? ['setDefault'] : [],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . $this->render($add) . (new ListTable('xsa_patterns', $this->txt('cfg_tab_patterns'), [
            'title' => $column->text($this->txt('cfg_patterns_name')),
            'default' => $column->text($this->txt('map_pattern_default')),
            'columns' => $column->text($this->txt('cfg_patterns_fits')),
            'owner' => $column->text($this->txt('cfg_patterns_owner')),
        ], $records))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('setDefault', $this->txt('cfg_patterns_set_default'), $this->link('setDefault'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS)
            ->render();
    }

    /** Step 1 of a new pattern: column names typed in or a sample file. */
    private function columnsForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('columns'));
        $form->setTitle($this->txt('cfg_patterns_add'));
        $form->setShowTopButtons(false);
        $form->setMultipart(true);
        $columns = new \ilTextAreaInputGUI($this->txt('cfg_patterns_columns'), self::POST_COLUMNS);
        $columns->setInfo($this->txt('cfg_patterns_columns_info'));
        $columns->setRows(8);
        $form->addItem($columns);
        $sample = new \ilFileInputGUI($this->txt('cfg_patterns_sample'), 'xsa_sample');
        $sample->setSuffixes(self::SAMPLE_SUFFIXES);
        $sample->setInfo($this->txt('cfg_patterns_sample_info'));
        $form->addItem($sample);
        $form->addCommandButton($this->cmd('columns'), $this->txt('cfg_patterns_next'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /** Reads the columns of step 1 and shows the field mapping. */
    private function readColumns(): string
    {
        $form = $this->columnsForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $columns = [];
        $sample = $form->getInput('xsa_sample');
        if (is_array($sample) && (string) ($sample['tmp_name'] ?? '') !== '') {
            try {
                $extension = strtolower(pathinfo((string) $sample['name'], PATHINFO_EXTENSION));
                $columns = PatternColumns::unique((new TableReader())->read((string) $sample['tmp_name'], $extension)->header);
            } catch (\Throwable $e) {
                $this->failure($this->e(sprintf($this->txt('cfg_patterns_file_error'), $e->getMessage())));
                $form->setValuesByPost();
                return $form->getHTML();
            }
        }
        if ($columns === []) {
            $columns = PatternColumns::parse((string) $form->getInput(self::POST_COLUMNS));
        }
        if ($columns === []) {
            $this->failure($this->txt('cfg_patterns_no_columns'));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        return $this->mappingPage($columns, null);
    }

    private function edit(): string
    {
        $pattern = $this->requirePattern();
        return $this->mappingPage(PatternColumns::of($pattern->map), $pattern);
    }

    /**
     * Step 2 (and editing): name, "one letter per" and one field of the
     * default letter template per column.
     *
     * @param list<string> $columns
     */
    private function mappingPage(array $columns, ?MappingPattern $pattern): string
    {
        $fields = $this->templateFields();
        if (is_string($fields)) {
            return $fields;
        }
        return $this->mappingForm($columns, $fields, $pattern)->getHTML();
    }

    /**
     * @param list<string> $columns
     * @param list<array{name: string, key: string, in_block: bool}> $fields
     */
    private function mappingForm(array $columns, array $fields, ?MappingPattern $pattern): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        if ($pattern !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM_ID, $pattern->id);
        }
        $form->setFormAction($this->formAction('save'));
        $this->ctrl->setParameter($this->gui, self::PARAM_ID, null);
        $form->setTitle($pattern === null ? $this->txt('cfg_patterns_add') : $pattern->title);
        $form->setShowTopButtons(false);

        $hidden = new \ilHiddenInputGUI(self::POST_COLUMNS);
        $hidden->setValue((string) json_encode($columns, JSON_UNESCAPED_UNICODE));
        $form->addItem($hidden);

        $title = new \ilTextInputGUI($this->txt('cfg_patterns_name'), self::POST_TITLE);
        $title->setRequired(true);
        $title->setMaxLength(255);
        $title->setInfo($this->txt('map_pattern_title_info'));
        $title->setValue($pattern?->title ?? '');
        $form->addItem($title);

        $saved = $pattern !== null ? PatternColumns::assigned($pattern->map) : [];
        $savedGroup = $pattern !== null ? HeaderCheck::key((string) ($pattern->map[PlaceholderMapping::GROUP] ?? '')) : '';
        $group = new \ilSelectInputGUI($this->txt('map_group'), self::POST_GROUP);
        $group->setOptions(['' => $this->txt('map_option_none')] + array_combine($columns, $columns));
        foreach ($columns as $column) {
            if (HeaderCheck::key($column) === $savedGroup) {
                $group->setValue($column);
            }
        }
        $group->setInfo($this->txt('map_group_info'));
        $form->addItem($group);

        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($this->txt('map_columns'));
        $section->setInfo($this->txt('cfg_patterns_map_info'));
        $form->addItem($section);

        $options = ['' => $this->txt('map_option_none')];
        foreach ($fields as $f) {
            $options[$f['key']] = '[' . $f['name'] . ']'
                . ($f['in_block'] ? ' ' . $this->txt('map_per_trainee') : '');
        }
        $options[PlaceholderMapping::EMAIL] = $this->txt('map_fixed_email') . ' – ' . $this->txt('map_fixed_group');
        foreach ($columns as $index => $column) {
            $input = new \ilSelectInputGUI($this->e($column), self::POST_COLUMN . $index);
            $input->setOptions($options);
            $input->setValue($saved[HeaderCheck::key($column)] ?? '');
            $form->addItem($input);
        }
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function save(): string
    {
        $pattern = $this->requestedId() > 0 ? $this->requirePattern() : null;
        $fields = $this->templateFields();
        if (is_string($fields)) {
            return $fields;
        }
        $post = $this->dic->http()->wrapper()->post();
        $toString = $this->dic->refinery()->kindlyTo()->string();
        $columns = json_decode($post->has(self::POST_COLUMNS) ? $post->retrieve(self::POST_COLUMNS, $toString) : '[]', true);
        $columns = PatternColumns::unique(is_array($columns) ? array_map('strval', $columns) : []);
        if ($columns === []) {
            $this->failure($this->txt('cfg_patterns_no_columns'), true);
            $this->redirect('add');
        }
        $form = $this->mappingForm($columns, $fields, $pattern);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $choices = [];
        foreach ($columns as $index => $column) {
            $choices[$index] = (string) $form->getInput(self::POST_COLUMN . $index);
        }
        $group = (string) $form->getInput(self::POST_GROUP);
        $map = PatternColumns::build(
            $columns,
            $choices,
            $group !== '' ? $group : null,
            array_column($fields, 'key'),
            array_values(array_column(array_filter($fields, static fn(array $f) => PlaceholderMapping::isEmailField($f['name'])), 'key')),
            $pattern?->map ?? []
        );
        $duplicate = MappingPattern::findDuplicate($this->repo()->getSchool(), MappingPattern::hashOf($map), $pattern?->id ?? 0);
        if ($duplicate !== null) {
            $this->failure($this->e(sprintf($this->txt('cfg_patterns_duplicate'), $duplicate->title)));
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $title = trim((string) $form->getInput(self::POST_TITLE));
        if ($pattern === null) {
            $this->repo()->create($title, $this->dic->user()->getId(), true, $map);
        } else {
            $pattern->title = $title;
            $this->repo()->update($pattern);
            $this->repo()->updateMap($pattern->id, $map);
        }
        $this->success('cfg_patterns_saved');
        $this->redirect('show');
    }

    /**
     * Assignable fields of the module's default letter template, or the
     * HTML of a box if there is none or it cannot be read.
     *
     * @return list<array{name: string, key: string, in_block: bool}>|string
     */
    private function templateFields(): array|string
    {
        $repo = new LetterTemplateRepository($this->dic->database(), TrainerConsultationDayModule::ID);
        $template = $repo->get($repo->defaultId());
        $files = new ResourceFiles($this->dic->resourceStorage());
        $toTemplates = $this->ui->button()->standard(
            $this->txt('cfg_tab_templates'),
            $this->ctrl->getLinkTarget($this->gui, 'templates' . TrainerConsultationDayModule::ID . '_show')
        );
        if ($template === null || !$files->exists($template['rid'])) {
            return $this->render($this->ui->messageBox()->info($this->txt('cfg_patterns_no_template'))->withButtons([$toTemplates]));
        }
        try {
            $fields = (new TemplateMerger($files->getContent($template['rid']), $template['file_name']))->getPlaceholderInfo();
        } catch (\Throwable $e) {
            return $this->render($this->ui->messageBox()->failure(
                $this->e(sprintf($this->txt('cfg_patterns_template_error'), $e->getMessage()))
            )->withButtons([$toTemplates]));
        }
        return array_values(array_filter(
            $fields,
            static fn(array $f) => !PlaceholderMapping::isAutomatic($f['name']) && !PlaceholderMapping::hasAutomatic($f['name'])
        ));
    }

    private function setDefault(): string
    {
        $this->repo()->setDefault($this->requirePattern()->id);
        $this->success('cfg_patterns_default_set');
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $pattern = $this->requirePattern();
        $this->ctrl->setParameter($this->gui, self::PARAM_ID, $pattern->id);
        $form = $this->ui->input()->container()->form()
            ->standard($this->formAction('delete'), [])
            ->withSubmitLabel($this->lng('delete'));
        $this->ctrl->setParameter($this->gui, self::PARAM_ID, null);
        return $this->render($this->ui->messageBox()->confirmation(
            sprintf($this->txt('cfg_patterns_confirm_delete'), $pattern->title)
        ))
            . $this->render($form)
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('show')));
    }

    private function delete(): string
    {
        $this->repo()->delete($this->requirePattern()->id);
        $this->success('cfg_patterns_deleted');
        $this->redirect('show');
    }

    private function requestedId(): int
    {
        $id = ListTable::getRequestedId(self::NS);
        $query = $this->dic->http()->wrapper()->query();
        if ($id === 0 && $query->has(self::PARAM_ID)) {
            $id = $query->retrieve(self::PARAM_ID, $this->dic->refinery()->kindlyTo()->int());
        }
        return $id;
    }

    /** School-wide pattern from a row action, the query or the confirmation form. */
    private function requirePattern(): MappingPattern
    {
        $pattern = $this->repo()->get($this->requestedId());
        if ($pattern === null || !$pattern->school) {
            $this->failure($this->txt('map_pattern_not_found'), true);
            $this->redirect('show');
        }
        return $pattern;
    }

    private function repo(): MappingPatternRepository
    {
        return new MappingPatternRepository($this->dic->database());
    }
}
