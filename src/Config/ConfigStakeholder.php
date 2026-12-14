<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use ILIAS\ResourceStorage\Stakeholder\AbstractResourceStakeholder;

/**
 * Owner of files stored for the plugin (logo, letter templates) in the
 * ILIAS resource storage.
 */
final class ConfigStakeholder extends AbstractResourceStakeholder
{
    public function getId(): string
    {
        return 'xsa_config';
    }

    public function getOwnerOfNewResources(): int
    {
        return $this->default_owner;
    }
}
