<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Gui;

use SchoolAdministration\Modules\Submissions\Data\Column;

/**
 * Klassengeschäfte › Einrichten › Spalten: one row per column with title
 * and kind ("Abhaken" / "Text" / "Text ohne Erinnerung") and + and − (like the core text wizard;
 * js/sbm_columns.js). Every row keeps the id of its column, so a renamed
 * column keeps its ticks.
 */
final class ColumnWizardInputGUI extends \ilFormPropertyGUI
{
    /** @var list<array{id: ?int, title: string, kind: string}> */
    private array $rows = [];
    /** @var array<int, int> column id => entries: such a column keeps its kind (user decision 2026-12-18) */
    private array $counts = [];

    public function __construct(private readonly \ilPlugin $plugin, string $title, string $postVar)
    {
        parent::__construct($title, $postVar);
    }

    /** @param list<Column> $columns */
    public function setColumns(array $columns): void
    {
        $default = $this->plugin->txt('sbm_col_done');
        $this->rows = array_map(static fn(Column $c): array => ['id' => $c->id, 'title' => $c->label($default), 'kind' => $c->kind], $columns);
    }

    /** @param array<int, int> $counts column id => number of ticks and texts */
    public function setEntryCounts(array $counts): void
    {
        $this->counts = $counts;
    }

    public function setValueByArray(array $a_values): void
    {
        $this->rows = $this->posted();
    }

    public function checkInput(): bool
    {
        $this->rows = $this->posted();
        if ($this->getInput() === []) {
            $this->setAlert($this->plugin->txt('sbm_columns_none'));
            return false;
        }
        return true;
    }

    /** @return list<array{id: ?int, title: string, kind: string}> rows with a title, in their order */
    public function getInput(): array
    {
        return array_values(array_filter($this->rows, static fn(array $r): bool => $r['title'] !== ''));
    }

    /** @return list<array{id: ?int, title: string, kind: string}> */
    private function posted(): array
    {
        $body = $this->http->request()->getParsedBody();
        $posted = is_array($body) && is_array($body[$this->getPostVar()] ?? null) ? $body[$this->getPostVar()] : [];
        $get = static fn(string $k): array => is_array($posted[$k] ?? null) ? $posted[$k] : [];
        $ids = $get('id');
        $kinds = $get('kind');
        $rows = [];
        foreach ($get('title') as $i => $title) {
            $id = is_string($ids[$i] ?? null) && $ids[$i] !== '' && ctype_digit($ids[$i]) ? (int) $ids[$i] : null;
            $rows[] = [
                'id' => $id,
                'title' => is_string($title) ? trim(mb_substr($title, 0, 255)) : '',
                'kind' => Column::kind(is_string($kinds[$i] ?? null) ? $kinds[$i] : ''),
            ];
        }
        return $rows;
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
        $tpl = $this->plugin->getTemplate('tpl.sbm_columns.html', true, true);
        $glyph = $DIC->ui()->factory()->symbol()->glyph();
        $renderer = $DIC->ui()->renderer();
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES);
        $rows = $this->rows !== [] ? $this->rows : [['id' => null, 'title' => '', 'kind' => Column::CHECK]];
        foreach ($rows as $i => $row) {
            $tpl->setCurrentBlock('row');
            $tpl->setVariable('POST_VAR', $e($this->getPostVar()));
            $tpl->setVariable('ID', $e($this->getFieldId()));
            $tpl->setVariable('INDEX', (string) $i);
            $tpl->setVariable('COL_ID', $row['id'] !== null ? (string) $row['id'] : '');
            $tpl->setVariable('TITLE', $e($row['title']));
            $tpl->setVariable('TITLE_LABEL', $e($this->plugin->txt('sbm_column_title')));
            $tpl->setVariable('KIND_LABEL', $e($this->plugin->txt('sbm_column_kind')));
            $name = $e($this->getPostVar()) . '[kind][' . $i . ']';
            $tpl->setVariable('KIND_NAME', $name);
            if ($row['id'] !== null && ($this->counts[$row['id']] ?? 0) > 0) {
                // a disabled select is not posted: the kind goes in a hidden field
                $tpl->setVariable('KIND_ATTR', ' disabled="disabled"');
                $tpl->setVariable('LOCKED', '<input type="hidden" class="xsa-sbmcol-kind" id="' . $e($this->getFieldId()) . '_' . $i . '_lock" name="' . $name
                    . '" value="' . $e($row['kind']) . '"/> <span class="xsa-sbmcol-locked help-block">' . $e($this->plugin->txt('sbm_column_locked')) . '</span>');
            } else {
                $tpl->setVariable('KIND_ATTR', ' name="' . $name . '"');
            }
            foreach (Column::KINDS as $kind) {
                $tpl->setCurrentBlock('kind');
                $tpl->setVariable('KIND_VALUE', $kind);
                $tpl->setVariable('KIND_TEXT', $e($this->plugin->txt('sbm_kind_' . $kind)));
                $tpl->setVariable('KIND_SELECTED', $row['kind'] === $kind ? ' selected="selected"' : '');
                $tpl->parseCurrentBlock();
            }
            $tpl->setCurrentBlock('row');
            $tpl->setVariable('ADD_LABEL', $e($this->plugin->txt('sbm_column_add')));
            $tpl->setVariable('REMOVE_LABEL', $e($this->plugin->txt('sbm_column_remove')));
            $tpl->setVariable('ADD_BUTTON', $renderer->render($glyph->add()));
            $tpl->setVariable('REMOVE_BUTTON', $renderer->render($glyph->remove()));
            $tpl->parseCurrentBlock();
        }
        $tpl->setVariable('ELEMENT_ID', $e($this->getFieldId()));
        $main = $DIC->ui()->mainTemplate();
        $main->addJavaScript('assets/js/ServiceFormWizardInput.js');
        $main->addJavaScript($this->plugin->getDirectory() . '/js/sbm_columns.js');
        return $tpl->get();
    }
}
