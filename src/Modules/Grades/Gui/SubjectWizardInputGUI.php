<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Gui;

use SchoolAdministration\Modules\Grades\Data\GradeTemplate;
use SchoolAdministration\UI\Html;

/**
 * Kind "Fächer": rows of subject and teacher with + and − (like the core
 * text wizard input; js/subject_wizard.js). A subject may carry its weight
 * ("Mathematik = 2"). Only teachers of the Kollegium are offered.
 */
final class SubjectWizardInputGUI extends \ilFormPropertyGUI
{
    /** @var list<array{0: string, 1: int}> text as typed ("Mathematik = 2"), teacher */
    private array $rows = [];
    /** @var list<array{0: string, 1: float, 2: int}> */
    private array $parsed = [];

    /** @param array<int, string> $teachers usr id => name */
    public function __construct(
        private readonly \ilPlugin $plugin,
        string $title,
        string $postVar,
        private readonly array $teachers
    ) {
        parent::__construct($title, $postVar);
    }

    /** @param list<array{0: string, 1: float, 2?: int}> $rows title, weight, teacher */
    public function setRows(array $rows): void
    {
        $this->rows = array_map(static fn(array $r): array => [
            (float) $r[1] !== 1.0 ? $r[0] . ' = ' . \SchoolAdministration\Modules\Grades\Data\GradeScale::number((float) $r[1]) : (string) $r[0],
            (int) ($r[2] ?? 0),
        ], $rows);
    }

    public function setValueByArray(array $a_values): void
    {
        $this->rows = $this->postedRows();
    }

    /** @return list<array{0: string, 1: int}> */
    private function postedRows(): array
    {
        $posted = $this->postedValues();
        $rows = [];
        foreach ($posted['title'] as $i => $title) {
            $rows[] = [trim($title), (int) ($posted['usr'][$i] ?? 0)];
        }
        return $rows;
    }

    public function checkInput(): bool
    {
        $this->rows = $this->postedRows();
        $this->parsed = [];
        $errors = [];
        foreach ($this->rows as [$text, $usr]) {
            if ($text === '') {
                continue;
            }
            $one = GradeTemplate::parseColumns($text);
            if ($one['errors'] !== [] || $one['columns'] === []) {
                $errors[] = $text;
                continue;
            }
            if (!isset($this->teachers[$usr])) {
                $this->setAlert(sprintf($this->plugin->txt('grd_q_subject_teacher_missing'), Html::e($one['columns'][0][0])));
                return false;
            }
            $this->parsed[] = [$one['columns'][0][0], $one['columns'][0][1], $usr];
        }
        if ($errors !== []) {
            $this->setAlert(sprintf($this->plugin->txt('grd_q_subject_weight_invalid'), Html::e(implode(', ', $errors))));
            return false;
        }
        if ($this->parsed === []) {
            $this->setAlert($this->plugin->txt('grd_q_subjects_none'));
            return false;
        }
        return true;
    }

    /** @return list<array{0: string, 1: float, 2: int}> title, weight, teacher (after checkInput) */
    public function getInput(): array
    {
        return $this->parsed;
    }

    /** @return array{title: array<int, string>, usr: array<int, string>} */
    private function postedValues(): array
    {
        $body = $this->http->request()->getParsedBody();
        $posted = is_array($body) && is_array($body[$this->getPostVar()] ?? null) ? $body[$this->getPostVar()] : [];
        $clean = static fn($list): array => is_array($list) ? array_map(static fn($v): string => is_string($v) ? $v : '', $list) : [];
        return ['title' => $clean($posted['title'] ?? []), 'usr' => $clean($posted['usr'] ?? [])];
    }

    public function insert(\ilTemplate $a_tpl): void
    {
        $a_tpl->setCurrentBlock('prop_generic');
        $a_tpl->setVariable('PROP_GENERIC', $this->render());
        $a_tpl->parseCurrentBlock();
    }

    public function render(): string
    {
        global $DIC;
        $tpl = $this->plugin->getTemplate('tpl.subject_wizard.html', true, true);
        $glyph = $DIC->ui()->factory()->symbol()->glyph();
        $renderer = $DIC->ui()->renderer();
        $rows = $this->rows !== [] ? $this->rows : [['', 0]];
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES);
        foreach ($rows as $i => [$text, $usr]) {
            $options = ['0' => $this->plugin->txt('grd_q_subject_teacher_choose')] + array_map('strval', $this->teachers);
            foreach ($options as $value => $name) {
                $tpl->setCurrentBlock('option');
                $tpl->setVariable('OPT_VALUE', $e((string) $value));
                $tpl->setVariable('OPT_TEXT', $e($name));
                $tpl->setVariable('OPT_SELECTED', (int) $value === $usr ? ' selected="selected"' : '');
                $tpl->parseCurrentBlock();
            }
            $tpl->setCurrentBlock('row');
            $tpl->setVariable('POST_VAR', $e($this->getPostVar()));
            $tpl->setVariable('ID', $e($this->getFieldId()));
            $tpl->setVariable('INDEX', (string) $i);
            $tpl->setVariable('TITLE', $e($text));
            $tpl->setVariable('TITLE_LABEL', $e($this->plugin->txt('grd_q_subject')));
            $tpl->setVariable('USR_LABEL', $e($this->plugin->txt('grd_q_subject_teacher')));
            $tpl->setVariable('ADD_LABEL', $e($this->plugin->txt('grd_q_subject_add')));
            $tpl->setVariable('REMOVE_LABEL', $e($this->plugin->txt('grd_q_subject_remove')));
            $tpl->setVariable('ADD_BUTTON', $renderer->render($glyph->add()));
            $tpl->setVariable('REMOVE_BUTTON', $renderer->render($glyph->remove()));
            $tpl->parseCurrentBlock();
        }
        $tpl->setVariable('ELEMENT_ID', $e($this->getFieldId()));
        $main = $DIC->ui()->mainTemplate();
        $main->addJavaScript('assets/js/ServiceFormWizardInput.js');
        $main->addJavaScript($this->plugin->getDirectory() . '/js/subject_wizard.js');
        return $tpl->get();
    }
}
