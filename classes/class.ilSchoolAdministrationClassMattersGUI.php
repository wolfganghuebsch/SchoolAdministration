<?php

declare(strict_types=1);

use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\Submissions\Data\OpenItems;

/**
 * The sheet of an open Klassengeschäft, only for one of the own open items
 * (confirmed account link). They stand in the list "To-dos" (user decision
 * 2026-12-29); older links to their former page, e.g. in the calendar, lead there.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationClassMattersGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationClassMattersGUI
{
    public const PARAM = 'xsa_cm';

    private \ILIAS\DI\Container $dic;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
    }

    public function executeCommand(): void
    {
        $items = OpenItems::forUser($this->dic->database(), (int) $this->dic->user()->getId());
        if ($this->dic->ctrl()->getCmd() === 'file') {
            $this->deliver($items);
        }
        $this->dic->ctrl()->redirectByClass([ilUIPluginRouterGUI::class, ilSchoolAdministrationTodoGUI::class], 'show');
    }

    /** The sheet of one of the user's own open class matters, nothing else. */
    private function deliver(array $items): void
    {
        $query = $this->dic->http()->wrapper()->query();
        $entryId = $query->has(self::PARAM) ? $query->retrieve(self::PARAM, $this->dic->refinery()->kindlyTo()->int()) : 0;
        foreach ($items as $item) {
            if ($item['entry_id'] === $entryId && $item['file_rid'] !== '') {
                (new ResourceFiles($this->dic->resourceStorage()))->deliver($item['file_rid']);
                exit;
            }
        }
        $this->dic->ctrl()->redirectByClass([ilUIPluginRouterGUI::class, ilSchoolAdministrationTodoGUI::class], 'show');
    }
}
