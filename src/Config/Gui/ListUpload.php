<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Import\Table;
use SchoolAdministration\UI\CopyText;

/**
 * Upload of a list (CSV or xlsx) in a ConfigTab, with the prompt for the
 * user's own AI next to it (user decision 2026-12-15). The prompt is a
 * text file resources/<name>_<de|en>.txt.
 */
trait ListUpload
{
    /** @return list<string> */
    private static function listSuffixes(): array
    {
        return ['csv', 'xlsx'];
    }

    private function listUploadForm(string $title, string $info, string $postVar, string $importAction): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($title);
        $form->setDescription($info);
        $form->setFormAction($this->formAction($importAction));
        // upload or ILIAS file (user decision 2026-12-17)
        TableSource::addTo($form, $this->plugin, $postVar, $this->txt('cfg_list_source'), $this->txt('cfg_list_file_info'), self::listSuffixes());
        $form->addCommandButton($this->cmd($importAction), $title);
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /** The prompt heading, a short explanation and the copy button. */
    private function listPrompt(string $id, string $resource, string $heading, string $info): string
    {
        $dir = $this->plugin->getDirectory() . '/resources/';
        $file = $dir . $resource . '_' . ($this->dic->user()->getLanguage() === 'de' ? 'de' : 'en') . '.txt';
        $prompt = trim((string) @file_get_contents(is_file($file) ? $file : $dir . $resource . '_de.txt'));
        return '<h3>' . $this->e($heading) . '</h3>'
            . '<p>' . $this->e($info) . '</p>'
            . CopyText::html($id, $prompt, $this->txt('cfg_prompt_copy'), $this->txt('cfg_prompt_copied'), $heading);
    }

    /** The table of the uploaded or chosen ILIAS file, null if there is none or it cannot be read. */
    private function uploadedTable(\ilPropertyFormGUI $form): ?Table
    {
        return TableSource::read($this->dic, $form, self::listSuffixes());
    }
}
