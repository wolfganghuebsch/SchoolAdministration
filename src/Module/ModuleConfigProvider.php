<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Config\Gui\ConfigTab;

/**
 * Optional for modules: installation-wide settings of the module in the
 * plugin administration. Every active module that implements it gets
 * "Configure" in the module table ("Modules"); it opens these tabs with a
 * back tab "‹ Modules", without changes to the configuration GUI.
 * Settings per object stay in the object.
 */
interface ModuleConfigProvider
{
    /**
     * Sub tabs of the module's tab, in display order. Their ids must be
     * unique in the whole plugin administration (commands "<id>_<action>").
     *
     * @return list<ConfigTab>
     */
    public function getConfigSubTabs(\ilSchoolAdministrationConfigGUI $gui, \ilSchoolAdministrationPlugin $plugin): array;
}
