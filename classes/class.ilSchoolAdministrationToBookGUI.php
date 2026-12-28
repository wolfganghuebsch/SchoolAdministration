<?php

declare(strict_types=1);

use SchoolAdministration\Modules\ClassBook\Gui\MaterialGui;
use SchoolAdministration\Modules\ClassBook\Gui\ToBookButton;

/**
 * "Ins Klassenbuch" for a teacher with several class books: which one? The
 * day and the hour are asked in the class book itself.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationToBookGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationToBookGUI
{
    public function executeCommand(): void
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $refId = $query->has('ref_id') ? $query->retrieve('ref_id', $DIC->refinery()->byTrying([$DIC->refinery()->kindlyTo()->int(), $DIC->refinery()->always(0)])) : 0;
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $tpl = $DIC->ui()->mainTemplate();
        $books = MaterialGui::mayAdd($refId) ? ToBookButton::books($refId, (int) $DIC->user()->getId()) : [];
        if ($books === []) {
            $tpl->setOnScreenMessage('failure', $DIC->language()->txt('permission_denied'), true);
            $DIC->ctrl()->redirectToURL('ilias.php?baseClass=ilDashboardGUI');
        }
        $title = ilObject::_lookupTitle(ilObject::_lookupObjId($refId));
        $text = static fn(string $t): string => str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $tpl->loadStandardTemplate();
        $tpl->setTitle($plugin->txt('cb_to_book'));
        $DIC->tabs()->setBackTarget($DIC->language()->txt('back'), ilLink::_getLink($refId, ilObject::_lookupType($refId, true)));
        $links = array_map(static fn(array $b) => $DIC->ui()->factory()->link()->standard($text($b['title']), ToBookButton::link($b, $refId)), $books);
        $tpl->setContent('<p>' . $text(sprintf($plugin->txt('cb_to_book_which'), $title)) . '</p>'
            . $DIC->ui()->renderer()->render($DIC->ui()->factory()->listing()->unordered($links)));
        $tpl->printToStdout();
    }
}
