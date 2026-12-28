<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

/**
 * A module that decides who may create its entries in a School
 * Administration object (e.g. Notenabfrage: class teachers of the
 * Kollegium and the school management). On top of "write".
 */
interface CreationGate
{
    public function mayCreate(int $objId, int $refId, int $userId): bool;
}
