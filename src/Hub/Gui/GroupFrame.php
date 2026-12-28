<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub\Gui;

use SchoolAdministration\Hub\GroupTab;
use SchoolAdministration\School\Staff;

/**
 * An object of a group looks like a part of the group (user decision
 * 2026-12-27): path, title and tabs of the group stay, with ONE tab
 * "Schulias"; everything of the plugin is a sub tab below it.
 * ILIAS has only two rows of tabs: what used to be sub tabs becomes a view
 * control in the toolbar.
 *
 * The pages set tabs, sub tabs and back links as always; apply() moves them
 * one row down at the end, so no page has to know about the group.
 */
final class GroupFrame
{
    private const SUB_BACK = 'xsa_back';
    /** Tabs of the object itself that the group has too. */
    private const CORE_TABS = ['info_short', 'perm_settings'];
    private const TAB_CONTENT = 'content';
    private const TAB_SETTINGS = 'settings';

    public function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly \ilSchoolAdministrationPlugin $plugin,
        private readonly int $groupRefId
    ) {
    }

    /** Null: the object has no group or the person does not see the tab there (e.g. companies): the object looks as in the repository. */
    public static function of(int $objId, \ilSchoolAdministrationPlugin $plugin): ?self
    {
        global $DIC;
        $group = Staff::groupOf($objId);
        if ($group <= 0 || !$DIC['component.repository']->hasActivatedPlugin('xsatab')
            || GroupTab::link($group, (int) $DIC->user()->getId()) === null) {
            return null;
        }
        return new self($DIC, $plugin, $group);
    }

    /** "Magazin › … › group › Schulias" */
    public function showLocator(string $link): void
    {
        $this->dic['ilLocator']->addRepositoryItems($this->groupRefId);
        $this->dic['ilLocator']->addItem(GroupTab::label(), $link);
        $this->dic->ui()->mainTemplate()->setLocator();
    }

    /** One more step in the path, e.g. the consultation day that is open. */
    public function addToLocator(string $title, string $link): void
    {
        $this->dic['ilLocator']->addItem($title, $link);
        $this->dic->ui()->mainTemplate()->setLocator();
    }

    /** @param string $link start page of the object */
    public function apply(string $link, bool $inEntry): void
    {
        $tabs = $this->dic->tabs();
        $top = $tabs->target;
        $sub = $tabs->sub_target;
        $back = $tabs->back_target;
        $tabs->clearTargets();

        $this->showTitle();
        (new GroupTabs($this->dic, $this->groupRefId))->add($link);
        $tabs->activateTab(GroupTab::ID);

        // a page with nothing but the way back still shows it
        $tabs->setForcePresentationOfSingleTab($back !== '' || $top !== []);
        if ($back !== '') {
            $tabs->addSubTab(self::SUB_BACK, '‹ ' . $this->dic->language()->txt('back'), $back);
        }
        $active = '';
        foreach (self::ownTabs($top) as $tab) {
            $tabs->addSubTab($tab['id'], $inEntry ? $this->label($tab) : $this->hubLabel($tab), $tab['link'], $tab['frame']);
            if ($tab['activate'] ?? false) {
                $active = $tab['id'];
            }
        }
        $tabs->activateSubTab($active);
        $this->showSwitch($sub);
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/frame.css');
    }

    /**
     * Tabs of the object that go one row down: not Info and Permissions, the group has its own.
     *
     * @param list<array{id: string}> $tabs
     * @return list<array{id: string}>
     */
    public static function ownTabs(array $tabs): array
    {
        return array_values(array_filter($tabs, static fn(array $tab): bool => !in_array($tab['id'], self::CORE_TABS, true)));
    }

    /** Language variable of the name in the group, null: the usual name. */
    public static function nameKey(string $tabId): ?string
    {
        return match ($tabId) {
            self::TAB_CONTENT => 'grp_sub_content',
            self::TAB_SETTINGS => 'grp_sub_settings',
            default => null,
        };
    }

    public function showTitle(): void
    {
        $objId = \ilObject::_lookupObjId($this->groupRefId);
        $type = \ilObject::_lookupType($objId);
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->setTitle($this->dic->refinery()->encode()->htmlSpecialCharsAsEntities()->transform(\ilObject::_lookupTitle($objId)));
        $tpl->setTitleIcon(\ilObject::_getIcon($objId, 'big', $type), $this->dic->language()->txt('obj_' . $type));
        $tpl->setDescription('');
    }

    /** The former sub tabs, in front of the buttons of the page. */
    private function showSwitch(array $sub): void
    {
        if (count($sub) < 2) {
            return;
        }
        $modes = [];
        $active = null;
        foreach ($sub as $tab) {
            $label = $this->label($tab);
            $modes[$label] = $tab['link'];
            if ($tab['activate'] ?? false) {
                $active = $label;
            }
        }
        // the UI framework translates the label itself
        $switch = $this->dic->ui()->factory()->viewControl()->mode($modes, $this->plugin->getPrefix() . '_grp_switch');
        if ($active !== null) {
            $switch = $switch->withActive($active);
        }
        $toolbar = $this->dic->toolbar();
        $buttons = $toolbar->getItems();
        $toolbar->setItems([]);
        $toolbar->addComponent($switch);
        if ($buttons !== []) {
            $toolbar->addSeparator();
        }
        $toolbar->setItems([...$toolbar->getItems(), ...$buttons]);
    }

    /** "Inhalt" and "Einstellungen" are tabs of the group already. */
    private function hubLabel(array $tab): string
    {
        $key = self::nameKey($tab['id']);
        return $key !== null ? $this->plugin->txt($key) : $this->label($tab);
    }

    private function label(array $tab): string
    {
        return ($tab['dir_text'] ?? false) ? (string) $tab['text'] : $this->dic->language()->txt((string) $tab['text']);
    }
}
