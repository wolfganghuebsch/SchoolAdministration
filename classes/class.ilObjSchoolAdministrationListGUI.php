<?php

declare(strict_types=1);

class ilObjSchoolAdministrationListGUI extends ilObjectPluginListGUI
{
    public function initType(): void
    {
        $this->setType(ilSchoolAdministrationPlugin::ID);
    }

    public function getGuiClass(): string
    {
        return ilObjSchoolAdministrationGUI::class;
    }

    public function initCommands(): array
    {
        return [
            [
                'permission' => 'read',
                'cmd' => 'showContent',
                'default' => true,
            ],
            [
                'permission' => 'write',
                'cmd' => 'editProperties',
                'txt' => $this->txt('edit'),
                'default' => false,
            ],
        ];
    }

    public function getProperties(): array
    {
        $props = [];
        if (!ilObjSchoolAdministrationAccess::checkOnline($this->obj_id)) {
            $props[] = [
                'alert' => true,
                'property' => $this->txt('status'),
                'value' => $this->txt('offline'),
            ];
        }
        return $props;
    }
}
