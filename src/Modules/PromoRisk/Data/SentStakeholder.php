<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

use ILIAS\ResourceStorage\Stakeholder\AbstractResourceStakeholder;

/** Owner of the letters as sent (module Gefährdung der Versetzung) in the resource storage. */
final class SentStakeholder extends AbstractResourceStakeholder
{
    public function getId(): string
    {
        return 'xsa_pr_sent';
    }

    public function getOwnerOfNewResources(): int
    {
        return $this->default_owner;
    }
}
