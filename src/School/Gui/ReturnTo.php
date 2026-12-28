<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleTab;

/**
 * From a page of an entry into "Schüler*innen" or "Lehrkräfte" and back.
 * Those tabs are one level higher and not visible inside an entry (user
 * question 2026-12-27, "wo soll das sein?"): a hint there gets a button that
 * leads to the place, and the place shows the way back until it is used or
 * another page of the object is opened.
 */
final class ReturnTo
{
    public const PARAM = 'xsa_from';
    private const SESSION = 'xsa_return';

    /** Link into the management of the object; $from is the tab command of the entry to come back to. */
    public static function link(\ilSchoolAdministrationEntryGUI $gui, string $command, string $from): string
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, self::PARAM, self::pack($gui->getEntry()->id, $from));
        $link = $ctrl->getLinkTargetByClass([\ilObjSchoolAdministrationGUI::class, \ilSchoolAdministrationManageGUI::class], $command);
        $ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, self::PARAM, null);
        return $link;
    }

    public static function pack(int $entryId, string $command): string
    {
        return $entryId . '-' . $command;
    }

    /** @return array{0: int, 1: string}|null entry id and command */
    public static function unpack(string $value): ?array
    {
        return preg_match('/^([1-9]\d{0,9})-([A-Za-z_]{1,40})$/D', $value, $m) === 1 ? [(int) $m[1], $m[2]] : null;
    }

    /**
     * Only the pages of the tabs can be returned to, never a changing command
     * from a manipulated link.
     *
     * @param list<ModuleTab> $tabs
     */
    public static function allowed(string $command, array $tabs): bool
    {
        foreach ($tabs as $tab) {
            if ($tab->command === $command || self::allowed($command, $tab->subTabs)) {
                return true;
            }
        }
        return false;
    }

    /** The management page was opened from an entry: remember it. */
    public static function remember(int $objId): void
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        if (!$query->has(self::PARAM)) {
            return;
        }
        $from = self::unpack($query->retrieve(self::PARAM, $DIC->refinery()->kindlyTo()->string()));
        if ($from !== null) {
            \ilSession::set(self::SESSION, ['obj' => $objId, 'entry' => $from[0], 'cmd' => $from[1]]);
        }
    }

    public static function forget(): void
    {
        if (\ilSession::has(self::SESSION)) {
            \ilSession::clear(self::SESSION);
        }
    }

    /** "‹ Zurück zu „Blauer Brief“", empty if the page was not opened from an entry of this object. */
    public static function button(int $objId, \ilSchoolAdministrationPlugin $plugin): string
    {
        global $DIC;
        $from = \ilSession::get(self::SESSION);
        if (!is_array($from) || (int) ($from['obj'] ?? 0) !== $objId) {
            return '';
        }
        $entry = (new EntryRepository($DIC->database()))->get((int) $from['entry'], $objId);
        $module = $entry === null ? null : \SchoolAdministration\Module\ModuleRegistry::get($entry->module, $plugin);
        if ($entry === null || $module === null) {
            return '';
        }
        $ctrl = $DIC->ctrl();
        $class = \ilSchoolAdministrationEntryGUI::class;
        $command = self::allowed((string) $from['cmd'], $module->getBackendTabs()) ? (string) $from['cmd'] : 'showEntry';
        $ctrl->setParameterByClass($class, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $entry->id);
        $link = $ctrl->getLinkTargetByClass([\ilObjSchoolAdministrationGUI::class, $class], $command);
        $ctrl->setParameterByClass($class, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, null);
        $title = htmlspecialchars(sprintf($plugin->txt('return_to'), $entry->title), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<p>' . $DIC->ui()->renderer()->render($DIC->ui()->factory()->button()->standard($title, $link)) . '</p>';
    }
}
