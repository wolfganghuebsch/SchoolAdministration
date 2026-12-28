<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Import\Table;
use SchoolAdministration\Import\TableReader;

/**
 * Where a list (CSV or xlsx) comes from: "Datei hochladen" or "Datei aus
 * ILIAS wählen" (user decision 2026-12-17). The ILIAS file is only read,
 * never changed or kept. Used by every list upload of the plugin.
 */
final class TableSource
{
    public const POST_SOURCE = 'xsa_list_source';
    private const UPLOAD = 'upload';
    private const ILIAS = 'ilias';

    /** @param list<string> $suffixes */
    public static function addTo(\ilPropertyFormGUI $form, \ilPlugin $plugin, string $postVar, string $label, string $info, array $suffixes): void
    {
        $source = new \ilRadioGroupInputGUI($label, self::POST_SOURCE);
        $source->setRequired(true);
        $upload = new \ilRadioOption($plugin->txt('cfg_list_source_upload'), self::UPLOAD);
        $file = new \ilFileInputGUI($plugin->txt('cfg_list_file'), $postVar);
        $file->setSuffixes($suffixes);
        $file->setInfo($info);
        $file->setRequired(true);
        $upload->addSubItem($file);
        $source->addOption($upload);
        $ilias = new \ilRadioOption($plugin->txt('cfg_list_source_ilias'), self::ILIAS);
        $ilias->addSubItem(IliasFilePicker::input($plugin, $form, $plugin->txt('cfg_list_ilias_file'), $plugin->txt('cfg_list_ilias_file_info')));
        $source->addOption($ilias);
        $source->setValue(self::UPLOAD);
        $form->addItem($source);
    }

    /**
     * The table of the chosen file (after $form->checkInput()), null if
     * there is none or it cannot be read.
     *
     * @param list<string> $suffixes
     */
    public static function read(\ILIAS\DI\Container $dic, \ilPropertyFormGUI $form, array $suffixes): ?Table
    {
        if ((string) $form->getInput(self::POST_SOURCE) === self::ILIAS) {
            try {
                $file = (new IliasTemplateSource($dic))->readFile(IliasFilePicker::selectedRefId($form));
            } catch (\Throwable) {
                return null;
            }
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($extension, $suffixes, true)) {
                return null;
            }
            $path = \ilFileUtils::ilTempnam() . '.' . $extension;
            try {
                file_put_contents($path, $file['bytes']);
                return (new TableReader())->read($path, $extension);
            } catch (\Throwable) {
                return null;
            } finally {
                @unlink($path);
            }
        }
        $upload = $dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        foreach ($upload->getResults() as $result) {
            if (!$result->isOK()) {
                continue;
            }
            $extension = strtolower(pathinfo($result->getName(), PATHINFO_EXTENSION));
            if (!in_array($extension, $suffixes, true)) {
                return null;
            }
            try {
                return (new TableReader())->read($result->getPath(), $extension);
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }
}
