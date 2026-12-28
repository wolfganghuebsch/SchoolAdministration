<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module whose entries can be locked: then only the description may be
 * changed in "Settings › General", not the title.
 */
interface LockableEntry
{
    public function isLocked(Entry $entry): bool;

    /** The message of a locked entry (rendered), with the way to unlock it. */
    public function renderLock(\ilSchoolAdministrationEntryGUI $gui): string;
}
