<?php

declare(strict_types=1);

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryVisibility;
use SchoolAdministration\Module\FolderEntry;
use SchoolAdministration\Module\ModuleRegistry;

class ilObjSchoolAdministrationListGUI extends ilObjectPluginListGUI
{
    /** More upcoming entries are only counted ("and 2 more"). */
    private const MAX_ENTRIES = 3;

    /** Built for the dashboard (see getAsListItem()). */
    private bool $plain = false;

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
                'cmd' => 'showOverview',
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
        // shown in the list and under the title on every page of the object
        if (\SchoolAdministration\Demo\Demo::isDemo((int) $this->obj_id)) {
            $props[] = [
                'alert' => true,
                'property' => $this->txt('demo_status'),
                'value' => $this->txt('demo_status_value'),
            ];
        }
        return array_merge($props, $this->entryProperties());
    }

    /** The dashboard shows plain properties, one per name: all days in one line, without links. */
    public function getAsListItem(int $ref_id, int $obj_id, string $type, string $title, string $description): ?\ILIAS\UI\Component\Item\Item
    {
        $this->plain = true;
        try {
            return parent::getAsListItem($ref_id, $obj_id, $type, $title, $description);
        } finally {
            $this->plain = false;
        }
    }

    /**
     * The next consultation days with a link, so nobody has to open the
     * object to find them (user decision 2026-12-26): the same persons as in
     * the tab "Inhalt"; if the invitations are sent only with "write".
     */
    private function entryProperties(): array
    {
        global $DIC;
        $refId = (int) $this->ref_id;
        if ($refId <= 0 || !$DIC->access()->checkAccess('read', '', $refId)) {
            return [];
        }
        $write = $DIC->access()->checkAccess('write', '', $refId);
        $entries = array_values(array_filter(
            (new EntryRepository($DIC->database()))->getByObject((int) $this->obj_id),
            fn(Entry $e): bool => ModuleRegistry::isEnabled($e->module) && ModuleRegistry::get($e->module, $this->plugin) instanceof FolderEntry
        ));
        $entries = EntryVisibility::filter($entries, $write, (int) $DIC->user()->getId(), $this->plugin);
        // days of other classes this class takes part in, for its teachers (user decision 2026-12-26)
        if (\SchoolAdministration\School\Gui\EventsTab::mayEnter($refId, (int) $this->obj_id, (int) $DIC->user()->getId())) {
            foreach (\SchoolAdministration\Modules\TrainerConsultationDay\Data\GuestDays::upcoming($DIC->database(), (int) $this->obj_id) as $day) {
                $entries[] = $day['entry'];
            }
        }
        $entries = EntryVisibility::upcoming($entries, date('Y-m-d'));

        $props = [];
        $lines = [];
        foreach (array_slice($entries, 0, self::MAX_ENTRIES) as $entry) {
            $module = ModuleRegistry::get($entry->module, $this->plugin);
            $name = $this->txt($module->getTitleLangKey());
            $value = $this->e($entry->title . ($entry->eventDate !== null
                ? ', ' . ilDatePresentation::formatDate(new ilDate($entry->eventDate, IL_CAL_DATE))
                : ''));
            $state = $write && $entry->objId === (int) $this->obj_id && $module instanceof FolderEntry ? $module->folderState($entry) : [];
            if (!$entry->online) {
                $state[$this->txt('status')] = $this->txt('offline');
            }
            $props[] = ['alert' => false, 'property' => $name, 'value' => $value, 'link' => $this->entryLink($entry), 'newline' => true];
            $texts = [];
            foreach ($state as $label => $text) {
                $props[] = ['alert' => false, 'property' => $this->e($label), 'value' => $this->e($text)];
                $texts[] = $this->e($label . ': ' . $text);
            }
            $lines[$name][] = $value . ($texts !== [] ? ' (' . implode(', ', $texts) . ')' : '');
        }
        $more = count($entries) - self::MAX_ENTRIES;
        $moreText = $more > 0 ? $this->e(sprintf($this->txt('folder_more'), $more)) : '';
        if ($this->plain) {
            $props = [];
            foreach ($lines as $name => $texts) {
                $props[] = ['alert' => false, 'property' => $name, 'value' => implode('; ', $texts) . ($moreText !== '' ? ' ' . $moreText : '')];
            }
            return $props;
        }
        if ($moreText !== '') {
            $props[] = ['alert' => false, 'property' => '', 'value' => $moreText, 'link' => $this->getCommandLink('showContent'), 'newline' => true];
        }
        return $props;
    }

    /** Opens the entry like its card in the tab "Inhalt". */
    private function entryLink(Entry $entry): string
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $hub = ilObjSchoolAdministrationGUI::class;
        $gui = ilSchoolAdministrationEntryGUI::class;
        $param = ilSchoolAdministrationEntryGUI::PARAM_ENTRY;
        // the list is also built on pages of the object: keep the parameters of the page
        $ref = $ctrl->getParameterArrayByClass($hub)['ref_id'] ?? null;
        $id = $ctrl->getParameterArrayByClass($gui)[$param] ?? null;
        $ctrl->setParameterByClass($hub, 'ref_id', $this->ref_id);
        if ($entry->objId !== (int) $this->obj_id) {
            $day = \SchoolAdministration\Modules\TrainerConsultationDay\Gui\GuestDayPage::PARAM_DAY;
            $ctrl->setParameterByClass($hub, $day, $entry->id);
            $link = $ctrl->getLinkTargetByClass([ilObjPluginDispatchGUI::class, $hub], 'guestDay');
            $ctrl->setParameterByClass($hub, $day, null);
            $ctrl->setParameterByClass($hub, 'ref_id', $ref);
            return $link;
        }
        $ctrl->setParameterByClass($gui, $param, $entry->id);
        $link = $ctrl->getLinkTargetByClass([ilObjPluginDispatchGUI::class, $hub, $gui], 'showEntry');
        $ctrl->setParameterByClass($hub, 'ref_id', $ref);
        $ctrl->setParameterByClass($gui, $param, $id);
        return $link;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
