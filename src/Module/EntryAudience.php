<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module whose entries invite people from outside (parents, companies):
 * somebody invited to one entry of an object must not open the entry of
 * the other group by its address. Asked on every command, only for users
 * without "write".
 */
interface EntryAudience
{
    public function mayOpen(Entry $entry, int $userId): bool;
}
