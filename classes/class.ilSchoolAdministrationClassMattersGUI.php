<?php

declare(strict_types=1);

use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\Submissions\Data\OpenItems;

/**
 * "Klassengeschäfte": the open class matters of the logged-in student
 * (title, "Abgeben bis", the sheet), opened from the main bar. Shows ONLY
 * the own open items (confirmed account link); no other data of the
 * object. The sheet is delivered only for one of these items.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationClassMattersGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationClassMattersGUI
{
    private const PARAM = 'xsa_cm';

    private \ILIAS\DI\Container $dic;
    private ilSchoolAdministrationPlugin $plugin;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $this->plugin = $plugin;
    }

    public function executeCommand(): void
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $items = OpenItems::forUser($this->dic->database(), (int) $this->dic->user()->getId());
        if ($this->dic->ctrl()->getCmd() === 'file') {
            $this->deliver($items);
        }
        $tpl->loadStandardTemplate();
        $tpl->setTitle($this->plugin->txt('cm_mainbar'));
        $tpl->setTitleIcon(ilUtil::getImagePath('standard/icon_task.svg'));
        $tpl->setContent($this->list($items));
        $tpl->printToStdout();
    }

    /** @param list<array{entry_id: int, obj_id: int, title: string, deadline: ?string, file_rid: string}> $items */
    private function list(array $items): string
    {
        $ui = $this->dic->ui()->factory();
        $renderer = $this->dic->ui()->renderer();
        if ($items === []) {
            return $renderer->render($ui->messageBox()->success($this->plugin->txt('cm_none')));
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        $today = date('Y-m-d');
        $cards = [];
        foreach ($items as $item) {
            $properties = [];
            if ($item['deadline'] !== null) {
                $properties[$this->plugin->txt('sbm_deadline')] = date('d.m.Y', (int) strtotime($item['deadline']))
                    . ($item['deadline'] < $today ? ' – ' . $this->plugin->txt('cm_overdue') : '');
            }
            if ($item['missing'] !== []) {
                $properties[$this->plugin->txt('cm_missing')] = implode(', ', $item['missing']);
            }
            $properties[$this->plugin->txt('cm_class')] = ilObjSchoolAdministration::lookupClassTitle($item['obj_id']);
            $actions = [];
            if ($item['file_rid'] !== '' && $files->exists($item['file_rid'])) {
                $this->dic->ctrl()->setParameter($this, self::PARAM, $item['entry_id']);
                $actions[] = $ui->button()->standard(
                    sprintf($this->plugin->txt('cm_sheet'), $files->getFileName($item['file_rid'])),
                    $this->dic->ctrl()->getLinkTargetByClass([ilUIPluginRouterGUI::class, self::class], 'file')
                );
                $this->dic->ctrl()->setParameter($this, self::PARAM, null);
            }
            $content = $renderer->render($ui->listing()->descriptive(array_map('htmlspecialchars', $properties)));
            if ($actions !== []) {
                $content .= $renderer->render($actions);
            }
            $cards[] = $ui->panel()->sub($item['title'], $ui->legacy($content));
        }
        return '<p>' . htmlspecialchars($this->plugin->txt('cm_info')) . '</p>'
            . $renderer->render($ui->panel()->standard(sprintf($this->plugin->txt('cm_open'), count($items)), $cards));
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
        $this->dic->ctrl()->redirectByClass([ilUIPluginRouterGUI::class, self::class], 'show');
    }
}
