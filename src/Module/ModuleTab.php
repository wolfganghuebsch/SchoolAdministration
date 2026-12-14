<?php

declare(strict_types=1);

namespace SchoolAdministration\Module;

/**
 * A management tab of an entry. A main tab may have sub tabs (core:
 * ilTabsGUI::addSubTab); it then opens its first sub tab.
 */
final class ModuleTab
{
    /** @param list<ModuleTab> $subTabs */
    public function __construct(
        public readonly string $id,
        public readonly string $langKey,
        public readonly string $command,
        public readonly string $permission = 'write',
        public readonly array $subTabs = []
    ) {
    }

    /** Main tab with sub tabs; its command is the one of the first sub tab. */
    public static function withSubTabs(string $id, string $langKey, ModuleTab ...$subTabs): self
    {
        return new self($id, $langKey, $subTabs[0]->command, 'write', array_values($subTabs));
    }
}
