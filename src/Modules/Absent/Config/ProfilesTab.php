<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Absent\Data\ExportProfile;
use SchoolAdministration\Modules\Absent\Data\ExportProfileRepository;
use SchoolAdministration\Modules\Absent\Data\FormPackage;
use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Administration › General › Schulverwaltungsprogramm: the program and how
 * its data are imported, then the formats of the class master data (user
 * decision 2026-12-16): the columns are read from the header of a file
 * (the file and its rows are never kept), per column an example typed by
 * hand and the field of the plugin it fills (none required), with a
 * preview. The modules assign the merge fields of their Word files to the
 * columns themselves. Copy and delete (no export/import, user decision
 * 2026-12-16).
 */
final class ProfilesTab extends ConfigTab
{
    private const NS = 'xsa_absprof';
    private const PARAM = 'abs_profile';
    private const SUFFIXES = ['csv', 'txt', 'xlsx', 'xls', 'ods'];
    /** Field groups of the mapping form. */
    public const GROUPS = [
        'student' => ['class', 'key', 'last_name', 'first_name', 'salutation', 'birth_date', 'email', 'street', 'postal_code', 'city', 'phone', 'mobile'],
        'p1' => ['p1_last_name', 'p1_first_name', 'p1_street', 'p1_postal_code', 'p1_city', 'p1_phone', 'p1_mobile', 'p1_email'],
        'p2' => ['p2_last_name', 'p2_first_name', 'p2_street', 'p2_postal_code', 'p2_city', 'p2_phone', 'p2_mobile', 'p2_email'],
        'company' => ['c_name', 'c_street', 'c_postal_code', 'c_city', 'c_contact', 'c_contact_salutation', 'c_phone', 'c_email'],
    ];

    public function getId(): string
    {
        return 'absprofiles';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'add' => $this->backAnd($this->sampleForm(0)->getHTML()),
            'create' => $this->create(),
            'edit' => $this->edit(),
            'save' => $this->save(),
            'sample' => $this->backAnd($this->sampleForm($this->requiredProfile()->id)->getHTML()),
            'replaceSample' => $this->replaceSample(),
            'copy' => $this->copy(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            'saveProgram' => $this->saveProgram(),
            default => $this->show(),
        };
    }

    private function repo(): ExportProfileRepository
    {
        return new ExportProfileRepository($this->dic->database());
    }

    /** The program first, then how its data are imported (user decision 2026-12-16). */
    private function programForm(): \ilPropertyFormGUI
    {
        $sis = new \SchoolAdministration\School\SisSettings();
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('sis_program'));
        $form->setFormAction($this->formAction('saveProgram'));
        $program = new \ilRadioGroupInputGUI($this->txt('sis_program'), 'program');
        foreach (\SchoolAdministration\School\SisSettings::PROGRAMS as $id) {
            $program->addOption(new \ilRadioOption($this->txt('sis_program_' . $id), $id, $this->txt('sis_program_' . $id . '_info')));
        }
        $program->setValue($sis->program());
        $program->setInfo($this->txt('sis_program_info'));
        $form->addItem($program);
        $import = new \ilNonEditableValueGUI($this->txt('sis_import'), 'import_view');
        $import->setValue($this->txt('sis_import_' . $sis->import()));
        $import->setInfo($this->txt('sis_import_info'));
        $form->addItem($import);
        $form->addCommandButton($this->cmd('saveProgram'), $this->lng('save'));
        return $form;
    }

    private function saveProgram(): string
    {
        $form = $this->programForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($form);
        }
        (new \SchoolAdministration\School\SisSettings())->setProgram((string) $form->getInput('program'));
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function show(?\ilPropertyFormGUI $programForm = null): string
    {
        $html = Intro::html($this->plugin, 'sis_info') . ($programForm ?? $this->programForm())->getHTML()
            . '<h2>' . $this->e($this->txt('abs_profiles')) . '</h2>'
            . Intro::html($this->plugin, 'abs_cfg_profiles_info') . $this->render([
            $this->ui->button()->primary($this->txt('abs_profile_add'), $this->link('add')),
        ]);
        $profiles = $this->repo()->all();
        $usage = $this->forms()->byProfile();
        $records = [];
        foreach ($profiles as $p) {
            $mapped = count(array_filter($p->map, static fn(?string $c): bool => $c !== null));
            $records[] = [
                'id' => (string) $p->id,
                'data' => [
                    'title' => ListTable::text($p->title),
                    'columns' => ListTable::text(sprintf($this->txt('abs_profile_columns_count'), count($p->header), $mapped)),
                    'forms' => ListTable::text(implode(', ', $usage[$p->id] ?? []) ?: $this->txt('cfg_templates_unused')),
                ],
                'sort' => ['title' => $p->title],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_abs_profiles', $this->txt('abs_profiles'), [
            'title' => $column->text($this->lng('title')),
            'columns' => $column->text($this->txt('abs_profile_columns')),
            'forms' => $column->text($this->txt('abs_school_forms')),
        ], $records))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('copy', $this->txt('abs_profile_copy'), $this->link('copy'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS)
            ->render();
    }

    private function forms(): SchoolFormRepository
    {
        return new SchoolFormRepository($this->dic->database());
    }

    private function backAnd(string $html): string
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt('abs_profiles'), $this->link('show')));
        return $html;
    }

    private function requested(): ?ExportProfile
    {
        $id = ListTable::getRequestedId(self::NS);
        return $this->repo()->get($id > 0 ? $id : $this->queryInt(self::PARAM));
    }

    private function requiredProfile(): ExportProfile
    {
        $profile = $this->requested();
        if ($profile === null) {
            $this->redirect('show');
        }
        return $profile;
    }

    // ------------------------------------------------------------------
    // sample file: new export template or other columns

    private function sampleForm(int $profileId): \ilPropertyFormGUI
    {
        $this->ctrl->setParameter($this->gui, self::PARAM, $profileId > 0 ? $profileId : null);
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt($profileId > 0 ? 'abs_profile_sample' : 'abs_profile_add'));
        $form->setDescription($this->txt('abs_profile_sample_info'));
        $form->setFormAction($this->formAction($profileId > 0 ? 'replaceSample' : 'create'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        if ($profileId === 0) {
            $title = new \ilTextInputGUI($this->lng('title'), 'title');
            $title->setInfo($this->txt('abs_profile_title_info'));
            $title->setRequired(true);
            $title->setMaxLength(255);
            $form->addItem($title);
        }
        \SchoolAdministration\Config\Gui\TableSource::addTo($form, $this->plugin, 'sample', $this->txt('abs_profile_file'), $this->txt('abs_profile_file_info'), self::SUFFIXES);
        $form->addCommandButton($this->cmd($profileId > 0 ? 'replaceSample' : 'create'), $this->txt('abs_upload_button'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /** Header of the uploaded sample file; its rows are never kept. */
    private function uploadedHeader(\ilPropertyFormGUI $form): ?array
    {
        $table = \SchoolAdministration\Config\Gui\TableSource::read($this->dic, $form, self::SUFFIXES);
        if ($table === null) {
            return null;
        }
        $header = array_values(array_filter(array_map(static fn($h): string => trim((string) $h), $table->header), 'strlen'));
        return $header === [] ? null : $header;
    }

    private function create(): string
    {
        $form = $this->sampleForm(0);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->backAnd($form->getHTML());
        }
        $header = $this->uploadedHeader($form);
        if ($header === null) {
            $this->failure($this->txt('abs_profile_file_unreadable'));
            $form->setValuesByPost();
            return $this->backAnd($form->getHTML());
        }
        $id = $this->repo()->save(ExportProfile::suggested(trim((string) $form->getInput('title')), $header), $this->dic->user()->getId());
        $this->success('abs_profile_created');
        $this->ctrl->setParameter($this->gui, self::PARAM, $id);
        $this->redirect('edit');
    }

    private function replaceSample(): string
    {
        $profile = $this->requiredProfile();
        $form = $this->sampleForm($profile->id);
        if (!$form->checkInput()) {
            return $this->backAnd($form->getHTML());
        }
        $header = $this->uploadedHeader($form);
        if ($header === null) {
            $this->failure($this->txt('abs_profile_file_unreadable'));
            return $this->backAnd($form->getHTML());
        }
        // mapped columns that are still there stay; the others get the suggestion
        $suggested = ImportProfile::map($header);
        foreach ($profile->map as $field => $column) {
            $profile->map[$field] = $column !== null && in_array($column, $header, true) ? $column : $suggested[$field];
        }
        $profile->header = $header;
        $this->repo()->save($profile, 0);
        $this->success('abs_profile_sample_done');
        $this->ctrl->setParameter($this->gui, self::PARAM, $profile->id);
        $this->redirect('edit');
    }

    // ------------------------------------------------------------------
    // mapping: column of the file | example (by hand) | field of the plugin

    /** @return array<string, string> field => label, in the order of the groups */
    private function fieldLabels(): array
    {
        $labels = [];
        foreach (self::GROUPS as $names) {
            foreach ($names as $name) {
                $labels[$name] = $this->txt('abs_col_' . $name);
            }
        }
        return $labels;
    }

    private function edit(?string $error = null, ?ExportProfile $posted = null): string
    {
        $profile = $posted ?? $this->requiredProfile();
        $this->ctrl->setParameter($this->gui, self::PARAM, $profile->id);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('abs_profile_sample'), $this->link('sample')));
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $fieldOf = [];
        foreach ($profile->map as $field => $column) {
            if ($column !== null && $column !== '') {
                $fieldOf[$column] ??= $field;
            }
        }
        $rows = '';
        foreach ($profile->header as $i => $column) {
            $select = '<option value="">' . $this->e($this->txt('abs_profile_unused')) . '</option>';
            foreach (self::GROUPS as $group => $names) {
                $select .= '<optgroup label="' . $this->e($this->txt('abs_cols_' . $group)) . '">';
                foreach ($names as $name) {
                    $selected = ($fieldOf[$column] ?? null) === $name ? ' selected="selected"' : '';
                    $select .= '<option value="' . $this->e($name) . '"' . $selected . '>' . $this->e($this->txt('abs_col_' . $name)) . '</option>';
                }
                $select .= '</optgroup>';
            }
            $rows .= '<tr><th scope="row">' . $this->e($column) . '</th>'
                . '<td><input type="text" class="form-control input-sm" maxlength="255" name="ex[' . $i . ']" value="' . $this->e($profile->examples[$column] ?? '') . '"'
                . ' aria-label="' . $this->e(sprintf($this->txt('abs_profile_example_of'), $column)) . '"></td>'
                . '<td><select class="form-control input-sm" name="fld[' . $i . ']" aria-label="' . $this->e(sprintf($this->txt('abs_profile_field_of'), $column)) . '">' . $select . '</select></td></tr>';
        }
        $html = Intro::html($this->plugin, 'abs_profile_edit_info');
        if ($error !== null) {
            $html .= $this->render($this->ui->messageBox()->failure($this->e($error)));
        }
        $html .= '<form method="post" action="' . $this->e($action) . '">'
            . '<div class="form-group"><label for="xsa_profile_title">' . $this->e($this->lng('title')) . '</label>'
            . '<input type="text" class="form-control" id="xsa_profile_title" name="title" maxlength="255" required="required" value="' . $this->e($profile->title) . '">'
            . '<p class="help-block">' . $this->e($this->txt('abs_profile_title_info')) . '</p></div>'
            . '<div class="table-responsive"><table class="table table-condensed table-striped"><thead><tr>'
            . '<th scope="col">' . $this->e($this->txt('abs_profile_col_column')) . '</th>'
            . '<th scope="col">' . $this->e($this->txt('abs_profile_col_example')) . '</th>'
            . '<th scope="col">' . $this->e($this->txt('abs_profile_col_field')) . '</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<p><button type="submit" class="btn btn-primary" name="cmd[' . $this->e($this->cmd('save')) . ']">' . $this->e($this->lng('save')) . '</button></p>'
            . '</form>';
        return $this->backAnd($html . $this->preview($profile));
    }

    /** One line of the class list with the examples (only fields with a column). */
    private function preview(ExportProfile $profile): string
    {
        $head = '';
        $cells = '';
        foreach ($this->fieldLabels() as $field => $label) {
            $column = $profile->map[$field] ?? null;
            if ($column === null || $column === '') {
                continue;
            }
            $head .= '<th scope="col">' . $this->e($label) . '</th>';
            $cells .= '<td>' . $this->e($profile->examples[$column] ?? '') . '</td>';
        }
        if ($head === '') {
            return '';
        }
        return '<h3>' . $this->e($this->txt('abs_profile_preview')) . '</h3>'
            . '<p>' . $this->e($this->txt('abs_profile_preview_info')) . '</p>'
            . '<div class="table-responsive"><table class="table table-condensed"><thead><tr>' . $head . '</tr></thead>'
            . '<tbody><tr>' . $cells . '</tr></tbody></table></div>';
    }

    private function save(): string
    {
        $profile = $this->requiredProfile();
        $body = $this->dic->http()->request()->getParsedBody();
        $body = is_array($body) ? $body : [];
        $examples = is_array($body['ex'] ?? null) ? $body['ex'] : [];
        $fields = is_array($body['fld'] ?? null) ? $body['fld'] : [];
        $labels = $this->fieldLabels();
        $map = array_fill_keys(ImportProfile::fields(), null);
        $ex = [];
        $twice = [];
        foreach ($profile->header as $i => $column) {
            $value = $examples[$i] ?? '';
            if (is_string($value) && trim($value) !== '') {
                $ex[$column] = trim($value);
            }
            $field = $fields[$i] ?? '';
            if (!is_string($field) || !isset($labels[$field])) {
                continue;
            }
            if ($map[$field] !== null) {
                $twice[] = $labels[$field];
            }
            $map[$field] = $column;
        }
        $title = trim(is_string($body['title'] ?? null) ? $body['title'] : '');
        $profile->title = $title !== '' ? mb_substr($title, 0, 255) : $profile->title;
        $profile->map = $map;
        $profile->examples = ExportProfile::cleanExamples($ex, $profile->header);
        if ($twice !== []) {
            // every field has one column
            return $this->edit(sprintf($this->txt('abs_profile_field_twice'), implode(', ', array_unique($twice))), $profile);
        }
        $this->repo()->save($profile, 0);
        $this->success('cfg_saved');
        $this->ctrl->setParameter($this->gui, self::PARAM, $profile->id);
        $this->redirect('edit');
    }

    private function copy(): string
    {
        $profile = $this->requiredProfile();
        $copy = new ExportProfile(0, FormPackage::freeTitle(sprintf($this->txt('abs_profile_copy_title'), $profile->title), $this->repo()->titles()), $profile->header, $profile->map, $profile->examples);
        $id = $this->repo()->save($copy, $this->dic->user()->getId());
        $this->success('abs_profile_copied');
        $this->ctrl->setParameter($this->gui, self::PARAM, $id);
        $this->redirect('edit');
    }

    // ------------------------------------------------------------------
    // delete

    private function confirmDelete(): string
    {
        $profile = $this->requiredProfile();
        $this->ctrl->setParameter($this->gui, self::PARAM, $profile->id);
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('abs_profile_confirm_delete'));
        $confirm->addItem('id', (string) $profile->id, $this->e($profile->title));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $profile = $this->requiredProfile();
        $this->repo()->delete($profile->id);
        $this->success('abs_deleted');
        $this->redirect('show');
    }
}
