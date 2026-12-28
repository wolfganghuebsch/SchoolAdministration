<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use ILIAS\ResourceStorage\Stakeholder\AbstractResourceStakeholder;

/** Owner of the filed letters (FiledLetters) in the resource storage. */
final class FiledLetterStakeholder extends AbstractResourceStakeholder
{
    public function getId(): string
    {
        return 'xsa_letter_file';
    }

    public function getOwnerOfNewResources(): int
    {
        return $this->default_owner;
    }
}
