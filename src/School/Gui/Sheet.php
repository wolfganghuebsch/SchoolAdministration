<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

/**
 * Lists of the tabs Schüler*innen, Eltern and Betriebe as a sheet like in
 * Excel (user decision 2026-12-17), in the look of the Notenabfrage grid
 * (css/grade_grid.css, js/grade_grid.js, js/data_grid.js): a tick box per
 * row (posted as "<namespace>_ids[]", read by ListTable::getRequestedIds),
 * the name as link to the single view, then the columns; a cell is text or
 * an input (keys and paste like in Excel). Always sorted by name, no pages.
 */
final class Sheet
{
    /**
     * @param array<string, string> $columns column id => label
     * @param list<array{id: string, name: string, link: ?string, cells: array<string, array{value: string, input?: string, html?: string, center?: bool}>}> $rows
     *        "html": trusted markup (e.g. an icon) instead of the value; "center": a narrow centred column
     * @param string|null $namespace tick boxes "<namespace>_ids[]", null: none
     */
    public static function table(array $columns, array $rows, ?string $namespace, string $nameLabel): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $head = '';
        if ($namespace !== null) {
            $head .= '<th class="xsa-sel"><input type="checkbox" class="xsa-sel-all" aria-label="' . $e($nameLabel) . '"></th>';
        }
        $head .= '<th class="xsa-name xsa-corner">' . $e($nameLabel) . '</th>';
        foreach ($columns as $label) {
            $head .= '<th>' . $e($label) . '</th>';
        }
        $body = '';
        foreach ($rows as $r) {
            $row = '';
            if ($namespace !== null) {
                $row .= '<td class="xsa-sel"><input type="checkbox" class="xsa-sel-row" name="' . $e($namespace) . '_ids[]" value="' . $e($r['id'])
                    . '" aria-label="' . $e($r['name']) . '"></td>';
            }
            $name = $r['link'] !== null ? '<a href="' . $e($r['link']) . '">' . $e($r['name']) . '</a>' : $e($r['name']);
            $row .= '<th scope="row" class="xsa-name">' . $name . '</th>';
            foreach (array_keys($columns) as $id) {
                $cell = $r['cells'][$id] ?? ['value' => ''];
                if (isset($cell['input'])) {
                    $row .= '<td class="xsa-cell"><input type="text" class="xsa-grade" maxlength="1000" autocomplete="off" spellcheck="false"'
                        . ' name="' . $e($cell['input']) . '" value="' . $e($cell['value']) . '"'
                        . ' aria-label="' . $e($r['name'] . ', ' . $columns[$id]) . '"></td>';
                } else {
                    $row .= '<td class="xsa-cell xsa-text' . (($cell['center'] ?? false) ? ' xsa-center' : '') . '">'
                        . ($cell['html'] ?? $e($cell['value'])) . '</td>';
                }
            }
            $body .= '<tr>' . $row . '</tr>';
        }
        return '<div class="xsa-grade-scroll"><table class="xsa-grade-grid xsa-data-grid">'
            . '<thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /** Script and style of the sheet. */
    public static function assets(\ilPlugin $plugin): void
    {
        global $DIC;
        $tpl = $DIC->ui()->mainTemplate();
        $tpl->addJavaScript($plugin->getDirectory() . '/js/grade_grid.js');
        $tpl->addJavaScript($plugin->getDirectory() . '/js/data_grid.js');
        $tpl->addCss($plugin->getDirectory() . '/css/grade_grid.css');
    }

    /** A button that posts the sheet's form to a command (e.g. "E-Mail schreiben" for the ticked rows). */
    public static function button(string $command, string $label, bool $primary = false): string
    {
        return '<button type="submit" class="btn ' . ($primary ? 'btn-primary' : 'btn-default') . '" name="cmd[' . htmlspecialchars($command, ENT_QUOTES) . ']">'
            . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</button>';
    }
}
