<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Module\ModuleConfigProvider;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Modules": the module registry as a table like the core plugin list
 * (name, short description, version, status) with the row actions
 * "Configure" (modules with ModuleConfigProvider) and "Activate" /
 * "Deactivate". "Configure" opens the module's own settings with a back
 * tab "‹ Modules" (see ilSchoolAdministrationConfigGUI), like core opens a
 * plugin configuration from the plugin list.
 */
final class ModulesTab extends ConfigTab
{
    private const NS = 'xsa_cfg_mod';

    public function getId(): string
    {
        return 'modules';
    }

    public function getIntroKey(): ?string
    {
        return 'cfg_modules_info';
    }

    /** "Configure" only opens the settings, so "read" is enough. */
    public function readActions(): array
    {
        return ['show', 'configure'];
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'configure' => $this->configure(),
            'activate' => $this->toggle(true),
            'deactivate' => $this->toggle(false),
            default => $this->show(),
        };
    }

    private function show(): string
    {
        $column = $this->ui->table()->column();
        $records = [];
        foreach (ModuleRegistry::all($this->plugin) as $module) {
            $enabled = ModuleRegistry::isEnabled($module->getId());
            $disabled = [$enabled ? 'activate' : 'deactivate'];
            if (!$enabled || !$module instanceof ModuleConfigProvider || $module->getConfigSubTabs($this->gui, $this->plugin) === []) {
                $disabled[] = 'configure';
            }
            $records[] = [
                'id' => $module->getId(),
                'data' => [
                    'name' => ListTable::text($this->txt($module->getTitleLangKey())),
                    'description' => ListTable::text($this->txt($module->getDescriptionLangKey())),
                    'version' => ListTable::text((string) $this->plugin->getVersion()),
                    'status' => ListTable::text($this->txt($enabled ? 'cfg_modules_active' : 'cfg_modules_inactive')),
                ],
                'disabled' => $disabled,
            ];
        }
        $table = (new ListTable('xsa_cfg_modules', $this->txt('cfg_tab_modules'), [
            'name' => $column->text($this->txt('cfg_modules_name')),
            'description' => $column->text($this->txt('cfg_modules_description'))->withIsSortable(false),
            'version' => $column->text($this->txt('cfg_modules_version_col'))->withIsSortable(false),
            'status' => $column->text($this->txt('cfg_modules_status')),
        ], $records))
            ->withRowAction('configure', $this->txt('cfg_modules_configure'), $this->link('configure'), self::NS)
            ->withRowAction('activate', $this->txt('cfg_modules_activate'), $this->link('activate'), self::NS)
            ->withRowAction('deactivate', $this->txt('cfg_modules_deactivate'), $this->link('deactivate'), self::NS);
        return $table->render();
    }

    /** Opens the first sub tab of the module's settings. */
    private function configure(): string
    {
        $module = $this->requestedModule();
        $tabs = $module instanceof ModuleConfigProvider ? $module->getConfigSubTabs($this->gui, $this->plugin) : [];
        if ($tabs === []) {
            $this->redirect('show');
        }
        $this->ctrl->redirect($this->gui, $tabs[0]->getId() . '_show');
        exit;
    }

    private function toggle(bool $on): string
    {
        $module = $this->requestedModule();
        if ($module !== null) {
            $enabled = array_values(array_filter(ModuleRegistry::ids(), static fn(string $id) => ModuleRegistry::isEnabled($id)));
            $enabled = $on ? array_values(array_unique([...$enabled, $module->getId()])) : array_values(array_diff($enabled, [$module->getId()]));
            ModuleRegistry::saveEnabled($enabled);
            $this->success('cfg_saved');
        }
        $this->redirect('show');
    }

    private function requestedModule(): ?\SchoolAdministration\Module\ModuleInterface
    {
        $id = (string) (ListTable::getRequestedIds(self::NS)[0] ?? '');
        foreach (ModuleRegistry::all($this->plugin) as $module) {
            if ($module->getId() === $id) {
                return $module;
            }
        }
        return null;
    }
}
