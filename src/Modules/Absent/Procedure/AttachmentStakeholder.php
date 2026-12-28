<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use ILIAS\ResourceStorage\Stakeholder\AbstractResourceStakeholder;

/** Owner of the attachments of Absentismus procedure steps in the resource storage. */
final class AttachmentStakeholder extends AbstractResourceStakeholder
{
    public function getId(): string
    {
        return 'xsa_abs_attachment';
    }

    public function getOwnerOfNewResources(): int
    {
        return $this->default_owner;
    }
}
