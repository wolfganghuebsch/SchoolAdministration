<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Gui;

use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\PromoRisk\Data\LevelRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrEntry;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\Data\RiskLevel;
use SchoolAdministration\Modules\PromoRisk\StudentSync;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/** Shared helpers of the pages of a conference ("Gefährdung der Versetzung"). */
abstract class PrPage
{
    protected \ILIAS\DI\Container $dic;
    protected \ILIAS\UI\Factory $ui;
    protected \ilCtrlInterface $ctrl;
    protected PrRepository $repo;
    protected int $entryId;
    protected int $userId;

    public function __construct(
        protected readonly \ilSchoolAdministrationEntryGUI $gui,
        protected readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->repo = new PrRepository($DIC->database());
        $this->entryId = $gui->getEntry()->id;
        $this->userId = (int) $DIC->user()->getId();
    }

    abstract public function execute(string $command): string;

    /** The conference of the entry; the students follow Verwaltung › Klassenstammdaten. */
    protected function entry(): PrEntry
    {
        $entry = $this->repo->get($this->entryId);
        if ($entry === null) {
            $entry = \SchoolAdministration\Modules\PromoRisk\PromoRiskModule::newEntry($this->dic->database(), $this->entryId, $this->userId);
        }
        StudentSync::run($this->dic->database(), $this->objId(), $this->entryId);
        return $entry;
    }

    /** Hub object id (one object = one class). */
    protected function objId(): int
    {
        return (int) \ilObject::_lookupObjId($this->gui->getRefId());
    }

    /** The education programme of the object (Settings), 0 if none. */
    protected function trackId(): int
    {
        return \ilObjSchoolAdministration::lookupSchoolFormId($this->objId());
    }

    /** @return list<RiskLevel> levels of the object's education programme */
    protected function levels(): array
    {
        $track = $this->trackId();
        return $track > 0 ? (new LevelRepository($this->dic->database(), $this->plugin))->forTrack($track) : [];
    }

    /** Title of the class (Settings of the object). */
    protected function classTitle(): string
    {
        $own = (new \SchoolAdministration\School\ClassListRepository($this->dic->database(), $this->objId()))->ownClass();
        return (string) ($own['title'] ?? '');
    }

    /**
     * Instead of sending to another tab: what is still missing (conference
     * date, subjects), with a button to the tab where it is entered. '' if nothing.
     */
    protected function notReady(\SchoolAdministration\Modules\PromoRisk\Data\PrEntry $entry): string
    {
        if ($entry->conferenceDate === null) {
            [$key, $button, $command] = ['pr_missing_conference', 'pr_to_setup', 'prSetup'];
        } elseif ($entry->subjects === []) {
            [$key, $button, $command] = ['pr_missing_subjects', 'pr_to_subjects', 'prSubjects'];
        } else {
            return '';
        }
        return $this->render($this->ui->messageBox()->info($this->txt($key))->withButtons([
            $this->ui->button()->standard($this->txt($button), $this->ctrl->getLinkTarget($this->gui, $command)),
        ]));
    }

    /**
     * The programme with its risk levels must be there. If the class has no
     * programme yet it is chosen right here and the same page goes on (user
     * question 2026-12-27, "wo soll das sein?"). '' if nothing is missing.
     */
    protected function trackMissing(string $saveCommand): string
    {
        if ($this->trackId() > 0) {
            return $this->levels() === [] ? $this->render($this->ui->messageBox()->info($this->txt('pr_no_levels'))) : '';
        }
        $tracks = $this->tracks();
        if ($tracks === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('abs_class_no_forms')));
        }
        if (!$this->mayChooseTrack()) {
            return $this->render($this->ui->messageBox()->info($this->txt('pr_no_track') . ' ' . $this->txt('pr_no_track_ask')));
        }
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_no_track'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, $saveCommand));
        $form->setShowTopButtons(false);
        $select = new \ilSelectInputGUI($this->txt('hub_track'), 'track');
        $select->setOptions(['' => $this->dic->language()->txt('please_select')] + Html::options($tracks));
        $select->setInfo($this->txt('pr_track_info'));
        $select->setRequired(true);
        $form->addItem($select);
        $form->addCommandButton($saveCommand, $this->dic->language()->txt('save'));
        return $form->getHTML();
    }

    /** Saves the programme of the object (the same value as in its settings), then back to the page. */
    protected function saveTrack(string $page): never
    {
        $post = $this->dic->http()->wrapper()->post();
        $id = $post->has('track') ? $post->retrieve('track', $this->dic->refinery()->kindlyTo()->string()) : '';
        // chosen by somebody else in the meantime: that choice stays
        if ($this->isPost() && $this->mayChooseTrack() && $this->trackId() <= 0) {
            if (isset($this->tracks()[$id])) {
                $object = new \ilObjSchoolAdministration($this->gui->getRefId());
                $object->setSchoolFormId((int) $id);
                $object->update();
                $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
            } else {
                $this->message('failure', $this->txt('pr_track_choose'), true);
            }
        }
        $this->redirect($page);
    }

    private function mayChooseTrack(): bool
    {
        return \ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId());
    }

    /** @return array<string, string> id => title */
    private function tracks(): array
    {
        $tracks = [];
        foreach ((new SchoolFormRepository($this->dic->database()))->all() as $id => $title) {
            $tracks[(string) $id] = $title;
        }
        return $tracks;
    }

    protected function intro(string $key): string
    {
        return Intro::html($this->plugin, $key);
    }

    protected function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
    }

    protected function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $command);
        exit;
    }

    protected function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    protected function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    protected function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function isPost(): bool
    {
        return strtoupper($this->dic->http()->request()->getMethod()) === 'POST';
    }

    protected function studentName(array $student): string
    {
        return trim($student['last_name'] . ', ' . $student['first_name'], ', ');
    }

    protected static function date(?string $ymd): string
    {
        return $ymd !== null && $ymd !== '' ? date('d.m.Y', (int) strtotime($ymd)) : '';
    }
}
