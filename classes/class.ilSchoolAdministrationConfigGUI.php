<?php

declare(strict_types=1);


use SchoolAdministration\Config\Gui\AccountsTab;
use SchoolAdministration\Config\Gui\AreasTab;
use SchoolAdministration\Config\Gui\ConfigGroup;
use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\CronTab;
use SchoolAdministration\Config\Gui\LetterDetailsTab;
use SchoolAdministration\Config\Gui\ModulesTab;
use SchoolAdministration\Config\Gui\PermissionsTab;
use SchoolAdministration\Config\Gui\PrivacyTab;
use SchoolAdministration\Config\Gui\RegistrationTab;
use SchoolAdministration\Config\Gui\RolesTab;
use SchoolAdministration\Config\Gui\SystemTab;
use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleInterface;
use SchoolAdministration\Module\ModuleRegistry;

/**
 * Plugin configuration (Administration > Plugins > SchoolAdministration > Configure).
 *
 * Tabs with sub tabs (ilTabsGUI, like core administration nodes):
 * fixed, module-independent groups. Module settings open from the module
 * table ("Modules" > "Configure") with a back tab and the module's own
 * tabs (ModuleConfigProvider), like core opens a plugin configuration
 * from the plugin list; so 10+ modules do not crowd the tab bar. Each sub
 * tab is a ConfigTab;
 * commands have the form "<sub tab id>_<action>", so links stay the same
 * when a sub tab moves to another group. Viewing needs "read", every
 * other action "write" on the plugin administration.
 *
 * @ilCtrl_IsCalledBy ilSchoolAdministrationConfigGUI: ilObjComponentSettingsGUI
 * @ilCtrl_Calls ilSchoolAdministrationConfigGUI: ilSchoolAdministrationUploadHandlerGUI, ilPropertyFormGUI
 */
class ilSchoolAdministrationConfigGUI extends ilPluginConfigGUI
{
    /** @return list<ConfigGroup> */
    private function getGroups(ilSchoolAdministrationPlugin $plugin): array
    {
        $groups = [
            new ConfigGroup('general', $plugin->txt('cfg_group_general'), [
                new RolesTab($this, $plugin),
                new AreasTab($this, $plugin),
                new PermissionsTab($this, $plugin),
                new LetterDetailsTab($this, $plugin),
            ]),
            new ConfigGroup('access', $plugin->txt('cfg_group_access'), [
                new AccountsTab($this, $plugin),
                new RegistrationTab($this, $plugin),
            ]),
            new ConfigGroup('privacy', $plugin->txt('cfg_group_privacy'), [
                new PrivacyTab($this, $plugin),
                new CronTab($this, $plugin),
            ]),
            new ConfigGroup('modules', $plugin->txt('cfg_group_modules'), [
                new ModulesTab($this, $plugin),
            ]),
            new ConfigGroup('system', $plugin->txt('cfg_group_system'), [
                new SystemTab($this, $plugin),
            ]),
        ];
        return $groups;
    }

    /**
     * Settings of one module, opened via "Modules" > "Configure": the
     * module's sub tabs (ModuleConfigProvider), null if the module has none.
     */
    private function moduleConfig(ModuleInterface $module, ilSchoolAdministrationPlugin $plugin): ?ConfigGroup
    {
        if (!$module instanceof ModuleConfigProvider) {
            return null;
        }
        $subTabs = $module->getConfigSubTabs($this, $plugin);
        return $subTabs === [] ? null : new ConfigGroup('module_' . $module->getId(), $plugin->txt($module->getTitleLangKey()), $subTabs);
    }

    /** True if the current user may change the plugin administration. */
    public static function mayWrite(): bool
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $refId = $query->has('ref_id') ? $query->retrieve('ref_id', $DIC->refinery()->kindlyTo()->int()) : 0;
        return $refId > 0 && $DIC->rbac()->system()->checkAccess('write', $refId);
    }

    public function performCommand(string $cmd): void
    {
        global $DIC;
        $ctrl = $DIC->ctrl();

        if (strtolower((string) $ctrl->getNextClass($this)) === strtolower(ilSchoolAdministrationUploadHandlerGUI::class)) {
            $ctrl->forwardCommand(new ilSchoolAdministrationUploadHandlerGUI());
            return;
        }

        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $this->getPluginObject();
        // the mouse wheel over a form field scrolls the page and never changes a value
        $DIC->ui()->mainTemplate()->addJavaScript($plugin->getDirectory() . '/js/wheel.js');

        // async requests of the repository tree pickers (Areas)
        if (strtolower((string) $ctrl->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            $wrapper = $DIC->http()->wrapper();
            $toString = $DIC->refinery()->kindlyTo()->string();
            $postVar = $wrapper->post()->has('postvar') ? $wrapper->post()->retrieve('postvar', $toString)
                : ($wrapper->query()->has('postvar') ? $wrapper->query()->retrieve('postvar', $toString) : '');
            $ctrl->forwardCommand((new AreasTab($this, $plugin))->buildFormForPostVar($postVar));
            return;
        }
        [$tabId, $action] = array_pad(explode('_', $cmd, 2), 2, 'show');

        // module settings: own tabs with back tab "‹ Modules", like core
        // opens a plugin configuration from the plugin list
        foreach (ModuleRegistry::all($plugin) as $module) {
            $config = $this->moduleConfig($module, $plugin);
            if ($config === null || !$config->has($tabId)) {
                continue;
            }
            if (!ModuleRegistry::isEnabled($module->getId())) {
                $DIC->ui()->mainTemplate()->setOnScreenMessage('info', $plugin->txt('cfg_modules_configure_inactive'), true);
                $ctrl->redirect($this, 'modules_show');
            }
            $this->showModuleConfig($config, $tabId, $action, $plugin);
            return;
        }

        $groups = $this->getGroups($plugin);
        // the active group: the one with the requested sub tab, else the first
        $group = $groups[0];
        foreach ($groups as $g) {
            if ($g->has($tabId)) {
                $group = $g;
                break;
            }
        }
        $active = $group->subTabs[0];
        foreach ($group->subTabs as $tab) {
            if ($tab->getId() === $tabId) {
                $active = $tab;
                break;
            }
        }
        if ($active->getId() !== $tabId) {
            $action = 'show';
        }

        $tabs = $DIC->tabs();
        foreach ($groups as $g) {
            $tabs->addTab($g->id, $g->label, $ctrl->getLinkTarget($this, $g->subTabs[0]->getId() . '_show'));
        }
        $tabs->activateTab($group->id);
        if (count($group->subTabs) > 1) {
            foreach ($group->subTabs as $tab) {
                $tabs->addSubTab($tab->getId(), $plugin->txt($tab->getLangKey()), $ctrl->getLinkTarget($this, $tab->getId() . '_show'));
            }
            $tabs->activateSubTab($active->getId());
        }

        $this->executeTab($active, $action, $plugin);
    }

    /** Module settings: back tab, the module's sub tabs as tabs, title and breadcrumb "Modules › <module>". */
    private function showModuleConfig(ConfigGroup $config, string $tabId, string $action, ilSchoolAdministrationPlugin $plugin): void
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $active = $config->subTabs[0];
        foreach ($config->subTabs as $tab) {
            if ($tab->getId() === $tabId) {
                $active = $tab;
            }
        }
        $modulesLink = $ctrl->getLinkTarget($this, 'modules_show');
        $tabs = $DIC->tabs();
        $tabs->clearTargets();
        $tabs->setBackTarget($plugin->txt('cfg_group_modules'), $modulesLink);
        foreach ($config->subTabs as $tab) {
            $tabs->addTab($tab->getId(), $plugin->txt($tab->getLangKey()), $ctrl->getLinkTarget($this, $tab->getId() . '_show'));
        }
        $tabs->activateTab($active->getId());

        $tpl = $DIC->ui()->mainTemplate();
        $tpl->setTitle($plugin->txt('cfg_group_modules') . ' › ' . $config->label);
        $locator = $DIC['ilLocator'];
        $locator->addItem($plugin->txt('cfg_group_modules'), $modulesLink);
        $locator->addItem($config->label, $ctrl->getLinkTarget($this, $config->subTabs[0]->getId() . '_show'));
        $tpl->setLocator();

        $this->executeTab($active, $action, $plugin);
    }

    /** Write check, intro text, content of the sub tab. */
    private function executeTab(ConfigTab $active, string $action, ilSchoolAdministrationPlugin $plugin): void
    {
        global $DIC;
        if (!in_array($action, $active->readActions(), true) && !self::mayWrite()) {
            $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $DIC->language()->txt('permission_denied'), true);
            $DIC->ctrl()->redirect($this, $active->getId() . '_show');
        }
        $intro = $active->getIntroKey();
        $DIC->ui()->mainTemplate()->setContent(
            ($intro !== null ? '<p>' . htmlspecialchars($plugin->txt($intro), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '')
            . $active->execute($action)
        );
    }
}
