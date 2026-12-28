<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

/**
 * A module whose management tabs are the steps of a workflow: the tabs
 * depend on the entry, their labels show the state ("✓ 1. Date"), and
 * whoever manages the entry opens it at the first open step (there is no
 * separate view for these persons).
 */
interface EntryWorkflow
{
    /** @return list<ModuleTab> management tabs of this entry */
    public function getEntryTabs(\ilSchoolAdministrationEntryGUI $gui): array;

    /** Label of a tab or sub tab of this entry, null: the usual text. */
    public function getTabLabel(\ilSchoolAdministrationEntryGUI $gui, ModuleTab $tab): ?string;

    /** Command the entry opens with for the current user, null: the view for everyone. */
    public function getStartCommand(\ilSchoolAdministrationEntryGUI $gui): ?string;

    /** Command shown after the trainer preview. */
    public function getPreviewReturnCommand(): string;
}
