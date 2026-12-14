<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

/**
 * Top-level tab of the plugin administration with its sub tabs
 * (ilTabsGUI tab + sub tabs, like core administration nodes).
 */
final class ConfigGroup
{
    /**
     * @param string          $id      tab id
     * @param string          $label   tab label (already translated)
     * @param list<ConfigTab> $subTabs in display order; the first one opens by default
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $subTabs
    ) {
    }

    public function has(string $subTabId): bool
    {
        foreach ($this->subTabs as $tab) {
            if ($tab->getId() === $subTabId) {
                return true;
            }
        }
        return false;
    }
}
