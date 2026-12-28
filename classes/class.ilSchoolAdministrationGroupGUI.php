<?php

declare(strict_types=1);

use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\Gui\GroupFrame;
use SchoolAdministration\Hub\GroupSetup;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Hub\GroupTab;

/**
 * Tab "Schulias" of a group or course without an object yet (user
 * decision 2026-12-26): the first visit of an administrator makes it; the other teachers read who does it.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationGroupGUI: ilUIPluginRouterGUI
 */
class ilSchoolAdministrationGroupGUI
{
    public const PARAM = 'xsa_grp';

    private \ILIAS\DI\Container $dic;
    private ilSchoolAdministrationPlugin $plugin;
    private GroupSetup $setup;
    private int $groupRefId = 0;
    private int $userId;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin(ilSchoolAdministrationPlugin::ID);
        $this->plugin = $plugin;
        $this->setup = new GroupSetup($DIC);
        $this->userId = (int) $DIC->user()->getId();
        $query = $DIC->http()->wrapper()->query();
        if ($query->has(self::PARAM)) {
            $this->groupRefId = $query->retrieve(self::PARAM, $DIC->refinery()->kindlyTo()->int());
        }
    }

    public function executeCommand(): void
    {
        $tpl = $this->dic->ui()->mainTemplate();
        if (!GroupStaff::isGroup($this->groupRefId)
            || !$this->dic->access()->checkAccess('read', '', $this->groupRefId)
            || GroupTab::link($this->groupRefId, $this->userId) === null) {
            $tpl->setOnScreenMessage('failure', $this->dic->language()->txt('permission_denied'), true);
            $this->dic->ctrl()->redirectToURL('ilias.php?baseClass=ilDashboardGUI');
        }
        // set up in the meantime
        $objId = (new GroupLink($this->dic->database()))->objectOf($this->groupRefId);
        if ($objId > 0) {
            $this->open(GroupLink::aliveRef($objId));
        }
        $this->dic->ctrl()->setParameter($this, self::PARAM, $this->groupRefId);
        $post = $this->dic->http()->request()->getMethod() === 'POST';
        $cmd = (string) $this->dic->ctrl()->getCmd('show');
        $content = $this->show($post && $cmd === 'create');

        $tpl->loadStandardTemplate();
        $link = (string) GroupTab::link($this->groupRefId, $this->userId);
        $frame = new GroupFrame($this->dic, $this->plugin, $this->groupRefId);
        $frame->showLocator($link);
        $frame->apply($link, false);
        $tpl->setContent($content);
        $tpl->printToStdout();
    }

    /**
     * Nothing to set up (user decision 2026-12-26): the first visit of a
     * class teacher makes the object and opens it.
     */
    private function show(bool $evenIfOneWaits = false): string
    {
        $box = $this->dic->ui()->factory()->messageBox();
        if (!GroupStaff::maySetUp($this->groupRefId, $this->userId)) {
            return $this->dic->ui()->renderer()->render($box->info($this->plugin->txt('grp_not_yet')));
        }
        $problem = $this->setup->problem($this->userId);
        if ($problem !== null) {
            return $this->dic->ui()->renderer()->render($this->problemBox($problem));
        }
        // e.g. a class made in the repository before: an empty one would look as if its data were lost
        if (!$evenIfOneWaits && $this->setup->waitsForAssignment($this->groupRefId, $this->plugin)) {
            return $this->waitingForm()->getHTML();
        }
        $this->open($this->setup->open($this->groupRefId));
    }

    /** Who may change the plugin administration gets the way there, everybody else reads whom to ask. */
    private function problemBox(string $problem): \ILIAS\UI\Component\MessageBox\MessageBox
    {
        $ui = $this->dic->ui()->factory();
        $link = $problem === 'grp_no_folder' ? \SchoolAdministration\Config\ConfigLink::to('areas_create') : null;
        if ($link === null) {
            return $ui->messageBox()->info($this->plugin->txt($problem));
        }
        return $ui->messageBox()->info($this->plugin->txt($problem . '_admin'))
            ->withButtons([$ui->button()->standard($this->plugin->txt('chk_open_areas_create'), $link)]);
    }

    private function waitingForm(): ilPropertyFormGUI
    {
        $form = new ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this));
        $form->setTitle($this->plugin->txt('grp_exists_title'));
        $form->setDescription($this->plugin->txt('grp_exists'));
        $form->addCommandButton('create', $this->plugin->txt('grp_exists_new'));
        return $form;
    }

    private function open(int $refId): never
    {
        $this->dic->ctrl()->redirectToURL(ilLink::_getLink($refId, ilSchoolAdministrationPlugin::ID));
        exit;
    }
}
