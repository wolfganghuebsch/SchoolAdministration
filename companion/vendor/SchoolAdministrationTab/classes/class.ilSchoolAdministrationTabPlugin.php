<?php

declare(strict_types=1);

/**
 * Adds the tab "Klassendatenmanager" to ILIAS groups and courses. Belongs to the
 * repository object plugin SchoolAdministration (ID xsa), which decides
 * who sees the tab and where it leads. No data, no settings of its own.
 */
class ilSchoolAdministrationTabPlugin extends ilUserInterfaceHookPlugin
{
    public const ID = 'xsatab';
    public const PLUGIN_NAME = 'SchoolAdministrationTab';

    public function getPluginName(): string
    {
        return self::PLUGIN_NAME;
    }
}
