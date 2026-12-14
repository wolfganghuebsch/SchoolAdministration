<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

/**
 * One module entry (instance) inside a School Administration object (hub),
 * e.g. one trainer consultation day.
 */
final class Entry
{
    public function __construct(
        public readonly int $id,
        public readonly int $objId,
        public readonly string $module,
        public string $title,
        public string $description = '',
        public int $sort = 0,
        public readonly int $created = 0,
        /** Date (Y-m-d) if the module has one, else null. */
        public ?string $eventDate = null,
        /** Offline entries are only visible to users with "write" (like core objects). */
        public bool $online = true
    ) {
    }
}
