<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Modules\Absent\Data\ImportProfile;
use SchoolAdministration\Modules\Absent\Data\StudentImport;
use SchoolAdministration\School\ClassListRepository;
use SchoolAdministration\School\Gui\MissingBox;
use SchoolAdministration\UI\Html;

/**
 * Step "2. Daten": the class list is taken from the central class lists of
 * the object (Verwaltung › Klassenlisten, user decision 2026-12-16); columns
 * are found by name; missing ones are assigned by hand ("Spalten zuordnen"). A new upload updates known students (by
 * "Nr", else name and birth date); students no longer in the list stay
 * with their cases.
 */
final class DataGui extends AbsentPage
{
    public const COMMANDS = ['absData', 'absColumns', 'absColumnsSave', ...StudentListGui::COMMANDS];

    public function execute(string $command): string
    {
        return match ($command) {
            'absColumns' => $this->columns(),
            'absColumnsSave' => $this->saveColumns(),
            'absArchive', 'absRestore' => (new StudentListGui($this->gui, $this->plugin))->execute($command),
            default => $this->show(),
        };
    }

    /**
     * The students always follow Verwaltung › Klassenstammdaten (sync()
     * before every page of the class, user decision 2026-12-16): status and
     * the student list, no button to take them over.
     */
    private function show(): string
    {
        $count = $this->students->count($this->entryId);
        $html = $this->intro('abs_data_info');
        if ($this->classLists()->ownClass() === null || $count === 0) {
            return $html . MissingBox::students($this->gui, $this->plugin, 'absData');
        }
        return $html . $this->render($this->ui->messageBox()->info(sprintf($this->txt('abs_data_status'), $count)))
            . (new StudentListGui($this->gui, $this->plugin))->html();
    }

    /** The central class lists of the object (Verwaltung › Klassenlisten). */
    private function classLists(): ClassListRepository
    {
        return new ClassListRepository($this->dic->database(), (int) \ilObject::_lookupObjId($this->gui->getRefId()));
    }

    /** Takes the students from Schüler*innen, once per request, before every page of the class. */
    public function sync(): void
    {
        \SchoolAdministration\Modules\Absent\StudentSync::run(
            $this->dic->database(),
            (int) \ilObject::_lookupObjId($this->gui->getRefId()),
            $this->entryId,
            (int) $this->dic->user()->getId()
        );
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string|null>  $map
     */
    private function apply(array $rows, array $map): void
    {
        $import = new StudentImport($this->students->keys($this->entryId), $rows, $map);
        $result = $this->students->apply($this->entryId, $import);
        $this->classes->touch($this->entryId);
        $text = sprintf($this->txt('abs_data_read'), count($import->rows), $result['new'], $result['changed'], $result['unchanged']);
        if ($import->noBirthDate > 0) {
            $text .= ' ' . sprintf($this->txt('abs_data_no_birth'), $import->noBirthDate);
        }
        if ($import->skipped > 0) {
            $text .= ' ' . sprintf($this->txt('abs_data_skipped'), $import->skipped);
        }
        $this->message('success', $text, true);
    }

    // ---------------------------------------------------------------------
    // "Spalten zuordnen"
    // ---------------------------------------------------------------------

    private function columns(?\ILIAS\UI\Component\Input\Container\Form\Standard $form = null): string
    {
        $class = $this->schoolClass();
        if ($class->header === []) {
            $this->message('info', $this->txt('abs_columns_no_file'), true);
            $this->redirect('absData');
        }
        $profile = $this->profile($class);
        $source = '<p>' . $this->e($profile !== null
            ? sprintf($this->txt('abs_columns_profile'), $profile->title)
            : $this->txt('abs_columns_no_profile')) . '</p>';
        return $this->intro('abs_columns_info') . $source . $this->render($form ?? $this->columnsForm());
    }

    private function columnsForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $class = $this->schoolClass();
        $map = $this->columnMap($class);
        $options = [];
        foreach ($class->header as $column) {
            if ($column !== '') {
                $options[Html::key($column)] = Html::e($column);
            }
        }
        $field = $this->ui->input()->field();
        $inputs = [];
        foreach (ImportProfile::fields() as $name) {
            $required = in_array($name, ImportProfile::REQUIRED, true);
            $select = $field->select(
                $this->txt('abs_col_' . $name),
                $options,
                sprintf($this->txt('abs_col_usual'), implode(', ', ImportProfile::columnsOf($name)))
            )->withValue(isset($map[$name]) ? Html::key((string) $map[$name]) : null);
            $inputs[$name] = $required ? $select->withRequired(true) : $select;
        }
        $groups = \SchoolAdministration\Modules\Absent\Config\ProfilesTab::GROUPS;
        $sections = [];
        foreach ($groups as $group => $names) {
            $sections[$group] = $field->section(
                array_intersect_key($inputs, array_flip($names)),
                $this->txt('abs_cols_' . $group)
            );
        }
        return $this->ui->input()->container()->form()->standard($this->ctrl->getFormAction($this->gui, 'absColumnsSave'), $sections)
            ->withSubmitLabel($this->txt('abs_columns_save'));
    }

    private function saveColumns(): string
    {
        $form = $this->columnsForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->columns($form);
        }
        $chosen = [];
        $header = $this->schoolClass()->header;
        foreach ($data as $values) {
            foreach ((array) $values as $name => $column) {
                $chosen[(string) $name] = $column === null || $column === '' ? null : Html::unkey((string) $column, $header);
            }
        }
        $class = $this->schoolClass();
        // only what differs from the export template is the class's own choice (never changes the template)
        $auto = $this->columnMap($class, false);
        $own = array_filter($chosen, static fn(?string $c, string $f): bool => $c !== ($auto[$f] ?? null), ARRAY_FILTER_USE_BOTH);
        $this->classes->saveColumnMap($this->entryId, array_map(static fn(?string $c): string => (string) $c, $own));
        $pending = $this->classes->getPending($this->entryId);
        if ($pending !== null) {
            $this->classes->setPending($this->entryId, null);
            $this->apply($pending, $chosen);
        } else {
            // the stored rows are read through the new mapping
            $this->message('success', $this->txt('abs_columns_saved'), true);
        }
        $this->redirect('absData');
    }
}
