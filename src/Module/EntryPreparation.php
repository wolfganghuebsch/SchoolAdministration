<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

use SchoolAdministration\Hub\Entry;

/**
 * A module that prepares an entry before every page of it (view and
 * management, before the tabs are built), e.g. takes over the student data
 * of the object.
 */
interface EntryPreparation
{
    public function prepareEntry(Entry $entry): void;
}
