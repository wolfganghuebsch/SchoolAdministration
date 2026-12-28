<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module whose upcoming entries are already named in the ILIAS folder,
 * below the title of the object (user decision 2026-12-26).
 */
interface FolderEntry
{
    /**
     * State of an entry, only shown to users with "write". Never personal data.
     *
     * @return array<string, string> label => plain text
     */
    public function folderState(Entry $entry): array;
}
