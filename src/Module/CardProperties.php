<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module whose entries show own lines on their card in the hub list
 * instead of the date (e.g. Absentismus: number of running procedures).
 * Only counts or plain facts, never personal data.
 */
interface CardProperties
{
    /** @return array<string, string> label => plain text */
    public function cardProperties(Entry $entry): array;
}
