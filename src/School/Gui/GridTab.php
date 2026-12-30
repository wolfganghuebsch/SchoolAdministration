<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\School\ColumnChange;
use SchoolAdministration\School\Record;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * Schüler*innen › Tabelle bearbeiten (user decision 2026-12-17): the active
 * students as a grid like a spreadsheet (js/grade_grid.js: arrow keys,
 * paste from Excel), the columns chosen by each user ("Spalten wählen",
 * kept as a user preference per object). One "Speichern" for all changed
 * cells; "Ganze Spalte ändern" cleans the format, fills empty cells or
 * replaces a value in one column. Every change is logged for "Fürs
 * Sekretariat". Schülernummer and Klasse are shown, never changed.
 */
final class GridTab extends ConfigTab
{
    use SingleView;

    /** Tick boxes of the rows: the same as the student list (ListTable namespace). */
    private const NS = 'xsa_stu';
    private const POST_CELLS = 'xsa_grid';
    private const POST_COLUMNS = 'xsa_grid_cols';
    private const POST_ITEM = 'xsa_grid_item';
    private const POST_ACTION = 'xsa_grid_action';
    private const POST_FROM = 'xsa_grid_from';
    private const POST_TO = 'xsa_grid_to';
    private const PREF = 'xsa_grid_';
    /** Shown until the user chooses own columns. */
    private const DEFAULT_ITEMS = ['email', 'phone', 'mobile', 'c_name', 'c_contact'];

    public function getId(): string
    {
        return 'grid';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save', 'apply' => $this->save($action === 'apply'),
            'mail', 'archive' => $this->forRows($action),
            'archivedList' => $this->archivedPage(),
            'columns' => $this->columnsPage(),
            'saveColumns' => $this->saveColumns(),
            default => $this->page(),
        };
    }

    // ---------------------------------------------------------------------
    // Columns of the user
    // ---------------------------------------------------------------------

    /** @return list<string> every item that can be a column */
    private function allItems(): array
    {
        return array_values(array_diff(
            Record::allItems($this->editor()->students(), $this->editor()->map()),
            ['last_name', 'first_name']
        ));
    }

    /** @return list<string> the chosen columns (in the order of all items) */
    private function chosen(): array
    {
        $raw = $this->dic->user()->getPref(self::PREF . $this->gui->getSchoolObjId());
        $chosen = is_string($raw) ? json_decode($raw, true) : null;
        $chosen = is_array($chosen) ? array_map('strval', $chosen) : self::DEFAULT_ITEMS;
        return array_values(array_intersect($this->allItems(), $chosen));
    }

    private function columnsForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('saveColumns'));
        $form->setTitle($this->txt('grid_columns'));
        $form->setDescription($this->txt('grid_columns_info'));
        $groups = [];
        foreach ($this->allItems() as $item) {
            $group = match (true) {
                str_starts_with($item, Record::COLUMN) => 'other',
                str_starts_with($item, 'p1_') => 'p1',
                str_starts_with($item, 'p2_') => 'p2',
                str_starts_with($item, 'c_') => 'company',
                default => 'student',
            };
            $groups[$group][$item] = $this->itemLabel($item);
        }
        $chosen = $this->chosen();
        foreach (['student', 'p1', 'p2', 'company', 'other'] as $group) {
            if (!isset($groups[$group])) {
                continue;
            }
            $input = new \ilCheckboxGroupInputGUI($this->txt('grid_group_' . $group), self::POST_COLUMNS . '_' . $group);
            foreach ($groups[$group] as $item => $label) {
                $input->addOption(new \ilCheckboxOption(Html::e($label), self::postVar($item)));
            }
            $input->setValue(array_values(array_map([self::class, 'postVar'], array_intersect(array_keys($groups[$group]), $chosen))));
            $form->addItem($input);
        }
        $form->addCommandButton($this->cmd('saveColumns'), $this->lng('save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function columnsPage(): string
    {
        return $this->columnsForm()->getHTML();
    }

    private function saveColumns(): never
    {
        $form = $this->columnsForm();
        $chosen = [];
        if ($form->checkInput()) {
            $byVar = [];
            foreach ($this->allItems() as $item) {
                $byVar[self::postVar($item)] = $item;
            }
            foreach (['student', 'p1', 'p2', 'company', 'other'] as $group) {
                $values = $form->getInput(self::POST_COLUMNS . '_' . $group);
                foreach (is_array($values) ? $values : [] as $var) {
                    if (isset($byVar[(string) $var])) {
                        $chosen[] = $byVar[(string) $var];
                    }
                }
            }
        }
        $this->dic->user()->writePref(self::PREF . $this->gui->getSchoolObjId(), (string) json_encode($chosen, JSON_UNESCAPED_UNICODE));
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // The grid
    // ---------------------------------------------------------------------

    /** Link to the single view of a student. */
    private function studentLink(int $id): string
    {
        $this->ctrl->setParameter($this->gui, 'xsa_stu_id', $id);
        $link = $this->ctrl->getLinkTarget($this->gui, 'classes_edit');
        $this->ctrl->setParameter($this->gui, 'xsa_stu_id', null);
        return $link;
    }

    private static function name(Student $s): string
    {
        return trim($s->lastName() . ', ' . $s->firstName(), ', ');
    }

    /** "ja" / "nein" / "–" (no date of birth) */
    private function adult(Student $s): string
    {
        $minor = $s->isMinorOn(new \DateTimeImmutable('today'));
        return $minor === null ? '–' : $this->lng($minor ? 'no' : 'yes');
    }

    /** Overview of the active students: the sheet to change them at once. */
    private function page(): string
    {
        $html = Intro::html($this->plugin, 'grid_info');
        $students = $this->editor()->students();
        if ($students === []) {
            return $html . $this->info($this->txt('gap_no_students'));
        }
        $toolbar = $this->dic->toolbar();
        $toolbar->addComponent($this->ui->button()->standard($this->txt('grid_columns'), $this->link('columns')));
        $toolbar->addComponent($this->ui->button()->standard($this->txt('cls_mail_all'), $this->ctrl->getLinkTarget($this->gui, 'classes_mailAll')));
        $html .= $this->missingHint($students);
        $items = $this->chosen();
        $map = $this->editor()->map();
        $columns = ['adult' => $this->txt('cls_col_adult')];
        foreach ($items as $item) {
            $columns[self::postVar($item)] = $this->itemLabel($item);
        }
        $rows = [];
        foreach ($students as $s) {
            $cells = ['adult' => ['value' => $this->adult($s)]];
            foreach ($items as $item) {
                $cell = ['value' => Record::value($s->row, $map, $item)];
                if (!in_array($item, Record::READ_ONLY, true)) {
                    $cell['input'] = self::POST_CELLS . '[' . $s->id . '][' . self::postVar($item) . ']';
                }
                $cells[self::postVar($item)] = $cell;
            }
            $rows[] = ['id' => (string) $s->id, 'name' => self::name($s), 'link' => $this->studentLink($s->id), 'cells' => $cells];
        }
        // the single view steps through the students in this order
        \SchoolAdministration\UI\ListTable::rememberOrder('xsa_class_students', array_map(static fn(array $r): string => $r['id'], $rows));
        Sheet::assets($this->plugin);
        return $html
            . '<form method="post" action="' . $this->e($this->formAction('save')) . '">'
            . $this->columnTools($items)
            . Sheet::table($columns, $rows, self::NS, $this->txt('grid_name'))
            . '<p class="help-block">' . $this->e($this->txt('grid_keys')) . '</p>'
            . '<div class="xsa-sheet-actions">' . $this->e($this->txt('grid_ticked')) . ' '
            . Sheet::button($this->cmd('mail'), $this->txt('mail_write')) . ' '
            . Sheet::button($this->cmd('archive'), $this->txt('cls_archive'))
            . ' &nbsp; ' . Sheet::button($this->cmd('save'), $this->lng('save'), true) . '</div>'
            . '</form>';
    }

    /**
     * Who was not in the last file: one box with the names and one button
     * to mark them as left (instead of a column "Status").
     *
     * @param list<Student> $students
     */
    private function missingHint(array $students): string
    {
        $repo = new \SchoolAdministration\School\ClassListRepository($this->dic->database(), $this->gui->getSchoolObjId());
        $class = $repo->ownClass();
        if ($class === null) {
            return '';
        }
        $missing = [];
        foreach ($repo->students($class['id']) as $row) {
            if (!$row['archived'] && !$row['in_last']) {
                $missing[] = (int) $row['id'];
            }
        }
        $names = [];
        foreach ($students as $s) {
            if (in_array($s->id, $missing, true)) {
                $names[] = self::name($s);
            }
        }
        if ($names === []) {
            return '';
        }
        $link = $this->ctrl->getLinkTarget($this->gui, 'classes_archive') . '&'
            . http_build_query([self::NS . '_ids' => array_map('strval', $missing)]);
        return $this->render($this->ui->messageBox()->info(
            sprintf($this->txt('grid_missing'), count($names), Html::e(implode('; ', $names)))
        )->withButtons([$this->ui->button()->standard($this->txt('cls_archive'), $link)]));
    }

    /** "Ausgeschieden": the archived students, read only, "Zurückholen" for the ticked ones. */
    private function archivedPage(): string
    {
        $html = Intro::html($this->plugin, 'cls_archived_info');
        $students = $this->editor()->archivedStudents();
        if ($students === []) {
            return $html . $this->info($this->txt('cls_archived_none'));
        }
        $items = $this->chosen();
        $map = $this->editor()->map();
        $columns = ['adult' => $this->txt('cls_col_adult')];
        foreach ($items as $item) {
            $columns[self::postVar($item)] = $this->itemLabel($item);
        }
        $rows = [];
        foreach ($students as $s) {
            $cells = ['adult' => ['value' => $this->adult($s)]];
            foreach ($items as $item) {
                $cells[self::postVar($item)] = ['value' => Record::value($s->row, $map, $item)];
            }
            $rows[] = ['id' => (string) $s->id, 'name' => self::name($s), 'link' => LetterTab::filedLink($this->gui, $s->id, 'classes_archived'), 'cells' => $cells];
        }
        Sheet::assets($this->plugin);
        return $html
            . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'classes_restore')) . '">'
            . Sheet::table($columns, $rows, self::NS, $this->txt('grid_name'))
            . '<div class="xsa-sheet-actions">' . $this->e($this->txt('grid_ticked')) . ' '
            . Sheet::button('classes_restore', $this->txt('cls_restore'), true) . '</div>'
            . '</form>';
    }

    /** "Ganze Spalte ändern": column, what to do, the values; changed cells are saved first. */
    private function columnTools(array $items): string
    {
        $columns = '';
        foreach ($items as $item) {
            if (!in_array($item, Record::READ_ONLY, true)) {
                $columns .= '<option value="' . $this->e(self::postVar($item)) . '">' . $this->e($this->itemLabel($item)) . '</option>';
            }
        }
        if ($columns === '') {
            return '';
        }
        $actions = '';
        foreach (ColumnChange::ACTIONS as $action) {
            $actions .= '<option value="' . $action . '">' . $this->e($this->txt('grid_action_' . $action)) . '</option>';
        }
        $field = fn(string $name, string $label, string $extra = ''): string => '<div class="form-group"' . $extra . '>'
            . '<label for="' . $name . '">' . $this->e($label) . '</label> '
            . '<input type="text" class="form-control" id="' . $name . '" name="' . $name . '" maxlength="1000"></div> ';
        return '<div class="well well-sm form-inline xsa-grid-tools">'
            . '<strong>' . $this->e($this->txt('grid_tools')) . '</strong> '
            . '<div class="form-group"><label for="' . self::POST_ITEM . '" class="sr-only">' . $this->e($this->txt('grid_tools_column')) . '</label>'
            . '<select class="form-control" id="' . self::POST_ITEM . '" name="' . self::POST_ITEM . '">' . $columns . '</select></div> '
            . '<div class="form-group"><label for="' . self::POST_ACTION . '" class="sr-only">' . $this->e($this->txt('grid_tools_action')) . '</label>'
            . '<select class="form-control" id="' . self::POST_ACTION . '" name="' . self::POST_ACTION . '">' . $actions . '</select></div> '
            . $field(self::POST_FROM, $this->txt('grid_tools_from'), ' data-xsa-for="replace"')
            . $field(self::POST_TO, $this->txt('grid_tools_to'), ' data-xsa-for="fill replace"')
            . '<button type="submit" class="btn btn-default" name="cmd[' . $this->cmd('apply') . ']">' . $this->e($this->txt('grid_tools_apply')) . '</button>'
            . '<p class="help-block">' . $this->e($this->txt('grid_tools_info')) . '</p>'
            . '</div>';
    }

    /** @return array<string, string> post var => item of every changeable item */
    private function changeable(): array
    {
        $byVar = [];
        foreach ($this->allItems() as $item) {
            if (!in_array($item, Record::READ_ONLY, true)) {
                $byVar[self::postVar($item)] = $item;
            }
        }
        return $byVar;
    }

    /** Saves the changed cells of the posted sheet (only changed cells are sent); number of changes. */
    private function saveCells(array $post): int
    {
        $byVar = $this->changeable();
        $changed = 0;
        $cells = is_array($post[self::POST_CELLS] ?? null) ? $post[self::POST_CELLS] : [];
        foreach ($this->editor()->students() as $s) {
            $values = [];
            foreach (is_array($cells[(string) $s->id] ?? null) ? $cells[(string) $s->id] : [] as $var => $value) {
                if (isset($byVar[(string) $var]) && is_string($value)) {
                    $values[$byVar[(string) $var]] = $value;
                }
            }
            if ($values !== []) {
                $changed += $this->editor()->save($s, $values);
            }
        }
        return $changed;
    }

    private function post(): array
    {
        $post = $this->dic->http()->request()->getParsedBody();
        return is_array($post) ? $post : [];
    }

    /**
     * "E-Mail schreiben" / "Als ausgeschieden markieren" for the ticked
     * rows: changed cells are saved first, then the command of the list runs.
     */
    private function forRows(string $action): never
    {
        $changed = $this->saveCells($this->post());
        if ($changed > 0) {
            $this->savedMessage($changed);
        }
        if (\SchoolAdministration\UI\ListTable::getRequestedIds(self::NS) === []) {
            $this->failure($this->txt('grid_none_ticked'), true);
            $this->redirect('show');
        }
        (new ClassListsTab($this->gui, $this->plugin))->execute($action);
        $this->redirect('show');
    }

    /** Saves the changed cells; "apply" then changes the chosen column. */
    private function save(bool $apply): never
    {
        $post = $this->post();
        $byVar = $this->changeable();
        $changed = $this->saveCells($post);
        if ($apply) {
            $item = $byVar[(string) ($post[self::POST_ITEM] ?? '')] ?? null;
            $action = (string) ($post[self::POST_ACTION] ?? '');
            if ($item !== null && in_array($action, ColumnChange::ACTIONS, true)) {
                $from = trim((string) ($post[self::POST_FROM] ?? ''));
                $to = trim((string) ($post[self::POST_TO] ?? ''));
                $map = $this->editor()->map();
                foreach ($this->editor()->students() as $s) {
                    $new = ColumnChange::value($item, $action, Record::value($s->row, $map, $item), $from, $to);
                    if ($new !== null) {
                        $changed += $this->editor()->save($s, [$item => $new]);
                    }
                }
            }
        }
        $this->savedMessage($changed);
        $this->redirect('show');
    }
}
