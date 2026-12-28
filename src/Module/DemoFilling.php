<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module that fills its new entry with an example (Einstellungen ›
 * Demodaten). Called after entryCreated(); the students of the object are
 * already there. Never sends a mail.
 */
interface DemoFilling
{
    public function fillDemo(Entry $entry, int $userId): void;
}
