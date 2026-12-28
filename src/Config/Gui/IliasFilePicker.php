<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

/**
 * Legacy property form with the repository tree picker for one ILIAS file
 * (ilRepositorySelector2InputGUI, as in core). Its async requests reach the
 * configuration GUI as ilPropertyFormGUI with this post variable.
 */
final class IliasFilePicker
{
    public const POSTVAR = 'xsa_tpl_ref';

    public static function form(\ilPlugin $plugin, string $formAction, string $title, string $description): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($title);
        $form->setDescription($description);
        $form->setFormAction($formAction);
        $form->addItem(self::input($plugin, $form, $plugin->txt('cfg_templates_ilias_file'), $plugin->txt('cfg_templates_ilias_file_info')));
        return $form;
    }

    /** The tree picker alone, e.g. as sub item of an option "Datei aus ILIAS" in another form. */
    public static function input(\ilPlugin $plugin, \ilPropertyFormGUI $form, string $label, string $info): \ilRepositorySelector2InputGUI
    {
        $input = new \ilRepositorySelector2InputGUI($label, self::POSTVAR, false, $form);
        $input->setInfo($info);
        $input->setRequired(true);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', 'fold', 'file']);
        $explorer->setSelectableTypes(['file']);
        return $input;
    }

    public static function selectedRefId(\ilPropertyFormGUI $form): int
    {
        $value = $form->getInput(self::POSTVAR);
        return (int) (is_array($value) ? reset($value) : $value);
    }
}
