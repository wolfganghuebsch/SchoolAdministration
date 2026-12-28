<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module that decides per entry and person which management commands are
 * allowed (e.g. Notenabfrage: only the creator sets up the query, invited
 * teachers enter grades). Hides tabs and refuses commands; on top of the
 * other checks.
 */
interface EntryCommandGate
{
    public function mayRunCommand(Entry $entry, int $userId, string $command): bool;
}
