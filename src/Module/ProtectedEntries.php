<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module whose entries hold sensitive data (e.g. Absentismus): "write" on
 * the hub object is required AND the module decides per user, on top of
 * RBAC (never instead of it). Checked for the hub list, every command of
 * the entry and deleting. Entries of such modules have no reader view and
 * no preview.
 */
interface ProtectedEntries
{
    public function mayAccess(Entry $entry, int $userId): bool;

    /** Who may delete the whole entry (fewer people than may see it). */
    public function mayDelete(Entry $entry, int $userId): bool;

    /** Called once after the hub created the entry (e.g. to record the creator). */
    public function entryCreated(Entry $entry, int $userId): void;
}
