<?php

declare(strict_types=1);


use SchoolAdministration\Config\Gui\AccountsTab;
use SchoolAdministration\Config\Gui\AreasTab;
use SchoolAdministration\Config\Gui\ConfigGroup;
use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\CronTab;
use SchoolAdministration\Config\Gui\LetterDetailsTab;
use SchoolAdministration\Config\Gui\ModulesTab;
use SchoolAdministration\Config\Gui\RegistrationTab;
use SchoolAdministration\Config\Gui\RolesTab;
use SchoolAdministration\Config\Gui\SystemTab;
use SchoolAdministration\Help\Gui\HelpButtons;
use SchoolAdministration\Help\Gui\HelpPage;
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
    /** Query parameter of the CSRF token of the session (see performCommand()). */
    private const TOKEN_PARAM = 'xsa_ct';
    private const TOKEN_SESSION = 'xsa_cfg_token';
    private const CMD_HELP = 'help_show';
    /** Only opens a form; hints on other pages link to it without a token. */
    private const FORM_COMMANDS = ['areas_create'];

    /** The CSRF token of the session, made on first use. */
    private static function token(): string
    {
        $token = (string) ilSession::get(self::TOKEN_SESSION);
        if (strlen($token) !== 32) {
            $token = bin2hex(random_bytes(16));
            ilSession::set(self::TOKEN_SESSION, $token);
        }
        return $token;
    }

    private static function hasValidToken(): bool
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $given = $query->has(self::TOKEN_PARAM) ? $query->retrieve(self::TOKEN_PARAM, $DIC->refinery()->kindlyTo()->string()) : '';
        return $given !== '' && hash_equals(self::token(), $given);
    }

    /** ilCtrl lets a command of a form through only with its token, but only for the address cmd=post. */
    private static function isCheckedByCtrl(): bool
    {
        global $DIC;
        return ($DIC->http()->request()->getQueryParams()['cmd'] ?? '') === 'post';
    }

    /** @return list<ConfigGroup> */
    private function getGroups(ilSchoolAdministrationPlugin $plugin): array
    {
        global $DIC;
        $newFeedback = (new \SchoolAdministration\Feedback\FeedbackRepository($DIC->database()))->countNew();
        $groups = [
            new ConfigGroup('general', $plugin->txt('cfg_group_general'), [
                new RolesTab($this, $plugin),
                new AreasTab($this, $plugin),
                new \SchoolAdministration\Config\Gui\AssignTab($this, $plugin),
                new \SchoolAdministration\Config\Gui\NameTab($this, $plugin),
                // education programmes and the formats of the class master data: used by every module
                // the school administration program with the formats of its files, then the programmes
                new \SchoolAdministration\Modules\Absent\Config\ProfilesTab($this, $plugin),
                new \SchoolAdministration\Config\Gui\TracksTab($this, $plugin),
                // grade scales: linked with the programmes, used by the Notenabfrage
                new \SchoolAdministration\Modules\Grades\Config\ScalesTab($this, $plugin),
                new LetterDetailsTab($this, $plugin),
                // mail texts of the polls of tab "Lehrkräfte" (shared by all modules)
                new \SchoolAdministration\Config\Gui\PollTextsTab($this, $plugin),
                // the central calendar of the school for tab "Termine" of the objects
                new \SchoolAdministration\Config\Gui\SchoolCalendarTab($this, $plugin),
                // questions about ILIAS and the plugin, answered by an AI
                new \SchoolAdministration\Config\Gui\HelpChatTab($this, $plugin),
            ]),
            new ConfigGroup('access', $plugin->txt('cfg_group_access'), [
                new AccountsTab($this, $plugin),
                new RegistrationTab($this, $plugin),
            ]),
            new ConfigGroup('privacy', $plugin->txt('cfg_group_privacy'), [
                new CronTab($this, $plugin),
            ]),
            new ConfigGroup('modules', $plugin->txt('cfg_group_modules'), [
                new ModulesTab($this, $plugin),
            ]),
            new ConfigGroup('system', $plugin->txt('cfg_group_system'), [
                new SystemTab($this, $plugin),
                new \SchoolAdministration\Config\Gui\CheckTab($this, $plugin),
                new \SchoolAdministration\Config\Gui\TransferTab($this, $plugin),
            ]),
            new ConfigGroup('feedback', $plugin->txt('cfg_group_feedback') . ($newFeedback > 0 ? ' (' . $newFeedback . ')' : ''), [
                new \SchoolAdministration\Config\Gui\FeedbackTab($this, $plugin),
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

        // async requests of the repository tree pickers (Areas, letter templates)
        if (strtolower((string) $ctrl->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            $wrapper = $DIC->http()->wrapper();
            $toString = $DIC->refinery()->kindlyTo()->string();
            $postVar = $wrapper->post()->has('postvar') ? $wrapper->post()->retrieve('postvar', $toString)
                : ($wrapper->query()->has('postvar') ? $wrapper->query()->retrieve('postvar', $toString) : '');
            if ($postVar === \SchoolAdministration\Config\Gui\IliasFilePicker::POSTVAR) {
                // file picker of the letter templates (only the tree is needed)
                $ctrl->forwardCommand(\SchoolAdministration\Config\Gui\IliasFilePicker::form($plugin, '', '', ''));
                return;
            }
            if ($postVar === \SchoolAdministration\School\Gui\EventSettingsTab::POSTVAR) {
                // group or course of the school calendar
                $form = new ilPropertyFormGUI();
                $form->addItem(\SchoolAdministration\School\Gui\EventSettingsTab::picker($plugin, $form));
                $ctrl->forwardCommand($form);
                return;
            }
            if ($postVar === \SchoolAdministration\Config\Gui\HelpChatTab::POSTVAR) {
                // the ILIAS manual of the help chat
                $form = new ilPropertyFormGUI();
                $form->addItem(\SchoolAdministration\Config\Gui\HelpChatTab::picker($plugin, $form));
                $ctrl->forwardCommand($form);
                return;
            }
            $ctrl->forwardCommand((new AreasTab($this, $plugin))->buildFormForPostVar($postVar));
            return;
        }
        [$tabId, $action] = array_pad(explode('_', $cmd, 2), 2, 'show');

        // CSRF: every link of this GUI carries a token of the session; a
        // request for anything but "show" without it is refused.
        // Forms are checked by ilCtrl or here (isCheckedByCtrl())
        $ctrl->setParameter($this, self::TOKEN_PARAM, self::token());
        if ($action !== 'show' && !in_array($cmd, self::FORM_COMMANDS, true) && !self::isCheckedByCtrl() && !self::hasValidToken()) {
            $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $plugin->txt('cfg_link_invalid'), true);
            $ctrl->redirect($this, $tabId . '_show');
        }

        // "Hilfe" and "Beispielszenarien", with the topics for the administration
        if ($cmd === self::CMD_HELP) {
            $DIC->ui()->mainTemplate()->setContent((new HelpPage($this, $cmd, $plugin, true))->render($ctrl->getLinkTarget($this, 'roles_show')));
            return;
        }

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
        $content = $active->execute($action);
        // what is missing before teachers can work; "Konfiguration prüfen" lists it itself
        $setup = $action === 'show' && $active->getId() !== 'check' && self::mayWrite()
            ? \SchoolAdministration\Config\Gui\SetupBox::html($this, $plugin)
            : '';
        $intro = $active->getIntroKey();
        $DIC->ui()->mainTemplate()->setHeaderActionMenu(HelpButtons::bar(
            HelpButtons::html($this, self::CMD_HELP, $plugin, [...($intro !== null ? [$intro] : []), 'cfg:' . $active->getId()])
        ));
        $DIC->ui()->mainTemplate()->setContent(
            $setup . ($intro !== null ? '<p>' . htmlspecialchars($plugin->txt($intro), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '')
            . $content
        );
    }
}
