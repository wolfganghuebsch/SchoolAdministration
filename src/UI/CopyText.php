<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

/**
 * A text (read-only unless $editable) with a button "copy to the clipboard" (e.g. a summary or
 * a prompt for the user's own AI). If the browser refuses the clipboard,
 * the text is selected so Ctrl+C works.
 */
final class CopyText
{
    public static function html(string $id, string $text, string $buttonLabel, string $copiedLabel, string $ariaLabel, bool $editable = false): string
    {
        global $DIC;
        $ui = $DIC->ui()->factory();
        $copied = json_encode($copiedLabel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $area = json_encode($id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $button = $ui->button()->primary($buttonLabel, '')->withAdditionalOnLoadCode(
            static fn(string $id): string => "document.getElementById('$id').addEventListener('click', function (e) {"
                . "e.preventDefault(); var b = this, t = document.getElementById($area);"
                . "var done = function () { b.textContent = $copied; };"
                . "var select = function () { t.focus(); t.select(); try { if (document.execCommand('copy')) { done(); } } catch (x) {} };"
                . "if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t.value).then(done, select); } else { select(); }"
                . "});"
        );
        // ILIAS templates drop "{Word}" from a text
        $e = static fn(string $v): string => str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $rows = min(30, max(6, substr_count($text, "\n") + 1));
        return '<p>' . $DIC->ui()->renderer()->render($button) . '</p>'
            . '<textarea id="' . $e($id) . '" class="form-control"' . ($editable ? '' : ' readonly') . ' rows="' . $rows . '" aria-label="' . $e($ariaLabel) . '">'
            . $e($text) . '</textarea>';
    }
}
