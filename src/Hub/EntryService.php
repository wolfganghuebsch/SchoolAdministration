<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Module\ModuleRegistry;

/**
 * Deletes and copies entries together with their module data.
 */
final class EntryService
{
    public function __construct(
        private readonly \ilPlugin $plugin,
        private readonly EntryRepository $entries
    ) {
    }

    public function delete(Entry $entry, bool $notify = true): void
    {
        ModuleRegistry::get($entry->module, $this->plugin)->deleteEntryData($entry, $notify);
        $this->entries->delete($entry->id);
    }

    /** Deletes all entries of a hub (the hub object went to the trash or is being deleted). */
    public function deleteAll(int $objId, bool $notify = true): void
    {
        foreach ($this->entries->getByObject($objId) as $entry) {
            $this->delete($entry, $notify);
        }
    }

    /** Copies all entries of a hub into another hub (object copy). */
    public function copyAll(int $fromObjId, int $toObjId): void
    {
        foreach ($this->entries->getByObject($fromObjId) as $entry) {
            $copy = $this->entries->create($toObjId, $entry->module, $entry->title, $entry->description, $entry->eventDate);
            if (!$entry->online) {
                $copy->online = false;
                $this->entries->update($copy);
            }
            ModuleRegistry::get($entry->module, $this->plugin)->copyEntryData($entry, $copy);
        }
    }
}
