<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * Common interface of all modules (trainer consultation day; later
 * timetable, reminder letters, absences ...).
 *
 * A School Administration object is a hub; each module entry inside it is
 * one instance of a module (Entry). Like an ILIAS course, everyone sees the
 * same view of an entry (renderView()); "write" only adds the button
 * "Manage", which opens the management tabs (getBackendTabs()) and "Settings".
 */
interface ModuleInterface
{
    /** Unique short ID, e.g. "trainerday". Only [a-z0-9]. */
    public function getId(): string;

    /** Language variable for the module's display name. */
    public function getTitleLangKey(): string;

    /** Language variable for a short explanation of the module ("Add module", Info). */
    public function getDescriptionLangKey(): string;

    /** True if an entry of this module has a date (shown in the hub, used by data protection). */
    public function hasDate(): bool;

    /**
     * Management tabs of an entry (users with "write"), in workflow order,
     * each with its sub tabs. The entry GUI adds "Settings" (general) last.
     *
     * @return ModuleTab[]
     */
    public function getBackendTabs(): array;

    /** The one view of an entry for everyone (read permission). */
    public function renderView(\ilSchoolAdministrationEntryGUI $gui): string;

    /**
     * Commands of the view that need only "read" (e.g. book an appointment).
     *
     * @return list<string>
     */
    public function getViewCommands(): array;

    /** Executes a command of getViewCommands() and returns the content. */
    public function executeViewCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string;

    /** ID of the management tab to highlight for a command. */
    public function getActiveTabId(string $command): string;

    /** ID of the sub tab to highlight for a command, null if the tab has none. */
    public function getActiveSubTabId(string $command): ?string;

    /** True if a user without "write" should see the entry in the hub. */
    public function isRelevantFor(Entry $entry, int $userId): bool;

    /** Short status text for the hub list, e.g. "2 data sources, 48 rows". */
    public function getStatus(Entry $entry): string;

    /**
     * Lines for the confirmation before an entry is deleted: what goes with
     * it (e.g. ILIAS group, booking pool, accounts, booked appointments).
     *
     * @return list<string>
     */
    public function getDeletionSummary(Entry $entry): array;

    /**
     * Deletes all module data of an entry (the entry or the hub is deleted).
     * $notify: persons whose accounts are deleted get an e-mail.
     */
    public function deleteEntryData(Entry $entry, bool $notify = true): void;

    /** Would deleting the entry send e-mails (it has accounts)? Then the confirmation offers to switch them off. */
    public function notifiesOnDelete(Entry $entry): bool;

    /** Copies the module data of an entry into a new entry (object copy). */
    public function copyEntryData(Entry $from, Entry $to): void;

    /** Executes a management command (write) and returns the HTML. */
    public function executeCommand(\ilSchoolAdministrationEntryGUI $gui, string $command): string;
}
