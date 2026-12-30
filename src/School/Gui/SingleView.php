<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\School\Record;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\UI\Html;

/**
 * Single views of the tabs Schüler*innen, Eltern and Betriebe (user
 * decision 2026-12-17): "‹ Vorige | n von m | Nächste ›" in the toolbar,
 * a form with only the fields of the tab, "Speichern" and "Speichern und
 * nächste ›". Every change is logged for "Fürs Sekretariat". Opened from
 * "Lücken finden", the view leads back there (link on top, "Speichern",
 * "Abbrechen"), with the filter chosen there.
 * For ConfigTab subclasses.
 */
trait SingleView
{
    private ?RecordEditor $editor = null;

    protected function editor(): RecordEditor
    {
        return $this->editor ??= new RecordEditor($this->dic->database(), $this->gui->getSchoolObjId(), (int) $this->dic->user()->getId());
    }

    /**
     * Order of the single views: the order the list was last shown in
     * (ListTable), the rest after it.
     *
     * @param list<string> $ids  all ids
     * @param list<string> $last ids in the order of the list
     * @return list<string>
     */
    protected static function viewOrder(array $ids, array $last): array
    {
        $ordered = array_values(array_intersect($last, $ids));
        return array_values(array_unique(array_merge($ordered, $ids)));
    }

    /** Link to the view of another id. */
    protected function viewLink(string $action, string $param, string $id): string
    {
        $this->ctrl->setParameter($this->gui, $param, $id);
        $link = $this->link($action);
        $this->ctrl->setParameter($this->gui, $param, null);
        return $link;
    }

    /** The next id after this one, null if it is the last. */
    protected static function nextId(array $order, string $current): ?string
    {
        $pos = array_search($current, $order, true);
        return $pos !== false && isset($order[$pos + 1]) ? $order[$pos + 1] : null;
    }

    /** "‹ Vorige | n von m | Nächste ›" in the toolbar. */
    protected function navigation(array $order, string $current, string $action, string $param): void
    {
        $pos = array_search($current, $order, true);
        if ($pos === false) {
            return;
        }
        $toolbar = $this->dic->toolbar();
        $prev = $this->ui->button()->standard($this->txt('rec_prev'), $pos > 0 ? $this->viewLink($action, $param, $order[$pos - 1]) : '#');
        $next = $this->ui->button()->standard($this->txt('rec_next'), isset($order[$pos + 1]) ? $this->viewLink($action, $param, $order[$pos + 1]) : '#');
        $toolbar->addComponent($pos > 0 ? $prev : $prev->withUnavailableAction());
        $toolbar->addText(sprintf($this->txt('rec_position'), $pos + 1, count($order)));
        $toolbar->addComponent(isset($order[$pos + 1]) ? $next : $next->withUnavailableAction());
    }

    /** The view was opened from "Lücken finden" (the links there carry its filter). */
    protected function fromGaps(): bool
    {
        return in_array($this->queryString(GapsTab::P_MODE), GapsTab::MODES, true);
    }

    /** Opened from "Lücken finden": keeps that in every link of the view and shows the way back. */
    protected function keepGaps(): void
    {
        if (!$this->fromGaps()) {
            return;
        }
        $this->ctrl->setParameter($this->gui, GapsTab::P_MODE, $this->queryString(GapsTab::P_MODE));
        $this->dic->tabs()->setBackTarget($this->txt('gap_back'), $this->ctrl->getLinkTarget($this->gui, 'gaps_show'));
    }

    /** After saving: the next view, back to "Lücken finden" if opened from there, else the same view. */
    protected function afterSave(string $action, string $param, string $current, ?string $next): never
    {
        $toNext = $this->saveAndNext($action) && $next !== null;
        if (!$toNext && $this->fromGaps()) {
            $this->ctrl->redirect($this->gui, 'gaps_show');
            exit;
        }
        $this->ctrl->setParameter($this->gui, $param, $toNext ? $next : $current);
        $this->redirect('edit');
    }

    /** Label of an item (its own label if given). */
    protected function itemLabel(string $item, ?string $label = null): string
    {
        if ($label !== null) {
            return $label;
        }
        $key = Record::langKey($item);
        return $key === null ? substr($item, strlen(Record::COLUMN)) : $this->txt($key);
    }

    protected static function postVar(string $item): string
    {
        return 'r' . substr(md5($item), 0, 12);
    }

    /**
     * @param array<string, string|null> $items item => own label (null: usual label)
     */
    protected function addItems(\ilPropertyFormGUI $form, Student $student, array $items, bool $readOnly = false): void
    {
        $map = $this->editor()->map();
        foreach ($items as $item => $label) {
            $value = Record::value($student->row, $map, (string) $item);
            if ($readOnly) {
                $input = new \ilNonEditableValueGUI(Html::e($this->itemLabel((string) $item, $label)), self::postVar((string) $item));
            } else {
                $input = new \ilTextInputGUI(Html::e($this->itemLabel((string) $item, $label)), self::postVar((string) $item));
                $input->setMaxLength(1000);
            }
            $input->setValue($value);
            $form->addItem($input);
        }
    }

    protected function addSection(\ilPropertyFormGUI $form, string $title, ?string $info = null): void
    {
        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($title);
        if ($info !== null) {
            $section->setInfo($info);
        }
        $form->addItem($section);
    }

    /**
     * @param list<string> $items
     * @return array<string, string> item => value of the form
     */
    protected static function readItems(\ilPropertyFormGUI $form, array $items): array
    {
        $values = [];
        foreach ($items as $item) {
            $values[$item] = trim((string) $form->getInput(self::postVar($item)));
        }
        return $values;
    }

    /** "Speichern", "Speichern und nächste ›" (if there is a next one), "Abbrechen" (back to where the view was opened). */
    protected function addSaveButtons(\ilPropertyFormGUI $form, bool $hasNext): void
    {
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        if ($hasNext) {
            $form->addCommandButton($this->cmd('saveNext'), $this->txt('rec_save_next'));
        }
        $form->addCommandButton($this->fromGaps() ? 'gaps_show' : $this->cmd('show'), $this->lng('cancel'));
    }

    /** Message after saving: how many changes went to "Fürs Sekretariat". */
    protected function savedMessage(int $changed): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            $changed === 0 ? $this->txt('rec_saved_nothing') : sprintf($this->txt('rec_saved'), $changed),
            true
        );
    }

    /** Which of the two save buttons was used. */
    protected function saveAndNext(string $action): bool
    {
        return $action === 'saveNext';
    }
}
