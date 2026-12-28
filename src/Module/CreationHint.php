<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

/** A module that is not offered for every class says why, on the page "Modul hinzufügen". */
interface CreationHint
{
    /** Plain text, '' if the module is offered. */
    public function creationHint(int $objId, int $refId, int $userId): string;
}
