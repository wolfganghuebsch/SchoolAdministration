<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\TrashPurge;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\ConsentMailer;
use SchoolAdministration\School\Staff;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/**
 * "1. Date › Include more classes" (user decision 2026-12-26): the other
 * classes of the day with their state, and the choice of further ones. The
 * class teachers of a chosen class get a mail and agree in their own class
 * (GuestDayPage); who is class teacher there needs no consent. A locked
 * day shows its classes, but changes none (DayLock).
 */
final class DayClassesGui
{
    public const COMMANDS = ['dayClasses', 'askClasses', 'askClassAgain', 'confirmDropClass', 'dropClass'];

    private const PARAM_CLASS = 'xsa_class';
    private const POST_CLASSES = 'classes';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private DayClasses $classes;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->classes = new DayClasses($DIC->database());
        $this->entryId = $gui->getEntry()->id;
    }

    /** Not on a day with a list of the old upload: it never takes students of an object. */
    public function isAvailable(): bool
    {
        return (new SchoolSource($this->dic->database()))->isSchoolDay($this->entryId);
    }

    public function execute(string $command): string
    {
        if (!$this->isAvailable()) {
            $this->dic->ctrl()->redirect($this->gui, 'settings');
        }
        return match ($command) {
            'askClasses' => $this->ask(),
            'askClassAgain' => $this->askAgain(),
            'confirmDropClass' => $this->confirmDrop(),
            'dropClass' => $this->drop(),
            default => $this->show(),
        };
    }

    // ---------------------------------------------------------------------
    // For the other pages of the day
    // ---------------------------------------------------------------------

    /** One line for step 1: "BFS1, BFS2 (Zustimmung angefragt)". */
    public function line(): string
    {
        $parts = [\ilObjSchoolAdministration::lookupClassTitle($this->gui->getEntry()->objId)];
        foreach ($this->classes->byEntry($this->entryId) as $objId => $c) {
            $parts[] = \ilObjSchoolAdministration::lookupClassTitle($objId)
                . ($c['state'] === DayClasses::ACCEPTED ? '' : ' (' . $this->txt('tcd_cls_short_' . $c['state']) . ')');
        }
        return implode(', ', $parts);
    }

    /** Before the day is marked as sent: which classes have not agreed; '' if none is open. */
    public static function openHint(\ilPlugin $plugin, int $entryId): string
    {
        global $DIC;
        $open = DayClasses::inState((new DayClasses($DIC->database()))->byEntry($entryId), DayClasses::ASKED);
        return $open === [] ? '' : ' ' . sprintf(
            $plugin->txt('tcd_cls_lock_hint'),
            implode(', ', array_map(static fn(int $id): string => \ilObjSchoolAdministration::lookupClassTitle($id), $open))
        );
    }

    // ---------------------------------------------------------------------
    // Page
    // ---------------------------------------------------------------------

    private function show(?\ilPropertyFormGUI $form = null): string
    {
        $back = $this->ui->button()->standard($this->txt('tcd_cls_back'), $this->link('settings'));
        return Intro::html($this->plugin, 'tcd_cls_info') . $this->chosen()
            . ($form ?? $this->form())->getHTML()
            . '<p>' . $this->render($back) . '</p>';
    }

    private function chosen(): string
    {
        $items = [];
        foreach ($this->classes->byEntry($this->entryId) as $objId => $c) {
            $item = $this->ui->item()->standard($this->e(\ilObjSchoolAdministration::lookupClassTitle($objId)))
                ->withDescription($this->e($this->stateText($c)));
            $drop = $this->ui->button()->standard($this->txt('tcd_cls_drop'), $this->link('confirmDropClass', $objId));
            if ($c['state'] === DayClasses::ACCEPTED) {
                $item = $item->withMainAction($drop);
            } else {
                $item = $item->withMainAction($this->ui->button()->standard($this->txt('tcd_cls_again'), $this->link('askClassAgain', $objId)))
                    ->withActions($this->ui->dropdown()->standard([
                        $this->ui->button()->shy($this->txt('tcd_cls_drop'), $this->link('confirmDropClass', $objId)),
                    ])->withLabel($this->dic->language()->txt('actions')));
            }
            $items[] = $item;
        }
        return $items === [] ? '' : $this->render($this->ui->panel()->listing()->standard(
            $this->txt('tcd_cls_chosen'),
            [$this->ui->item()->group('', $items)]
        ));
    }

    private function stateText(array $c): string
    {
        $at = $c['state'] === DayClasses::ASKED ? $c['asked_at'] : $c['answered_at'];
        return sprintf($this->txt('tcd_cls_state_' . $c['state']), date('d.m.Y', $at));
    }

    /**
     * Classes that can be asked: every other object of the school that is
     * not part of the day yet, the same education programme first.
     *
     * @return array<int, array{title: string, track: string, same: bool, teachers: bool, own: bool}>
     */
    private function candidates(): array
    {
        $db = $this->dic->database();
        $entry = $this->gui->getEntry();
        $chosen = $this->classes->byEntry($this->entryId);
        $tracks = (new SchoolFormRepository($db))->all();
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($entry->objId);
        $userId = (int) $this->dic->user()->getId();
        $result = [];
        $set = $db->query('SELECT id, school_form_id FROM xsa_data');
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['id'];
            // demo objects only among themselves: no mail, no real students
            if ($objId === $entry->objId || isset($chosen[$objId]) || Demo::isDemo($objId) !== Demo::isDemo($entry->objId) || !TrashPurge::isAlive($objId)) {
                continue;
            }
            $form = (int) ($row['school_form_id'] ?? 0);
            $result[$objId] = [
                'title' => \ilObjSchoolAdministration::lookupClassTitle($objId),
                'track' => (string) ($tracks[$form] ?? ''),
                'same' => $track > 0 && $form === $track,
                'teachers' => ConsentMailer::recipients($objId) !== [],
                'own' => Staff::isClassTeacher($objId, $userId),
            ];
        }
        uasort($result, static fn(array $a, array $b): int => $b['same'] <=> $a['same'] ?: strnatcasecmp($a['title'], $b['title']));
        return $result;
    }

    private function form(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'askClasses'));
        $form->setTitle($this->txt('tcd_cls_choose'));
        $form->setShowTopButtons(false);
        $candidates = $this->candidates();
        if ($candidates === []) {
            $none = new \ilNonEditableValueGUI($this->txt('tcd_cls_classes'));
            $none->setValue($this->txt('tcd_cls_none'));
            $form->addItem($none);
            return $form;
        }
        $group = new \ilCheckboxGroupInputGUI($this->txt('tcd_cls_classes'), self::POST_CLASSES);
        // nothing to choose as long as no other class has somebody who could agree
        $selectable = array_filter($candidates, static fn(array $c): bool => (bool) $c['teachers']) !== [];
        $group->setRequired($selectable);
        foreach ($candidates as $objId => $c) {
            $info = array_filter([$c['track'], match (true) {
                $c['own'] => $this->txt('tcd_cls_own'),
                !$c['teachers'] => $this->txt('tcd_cls_no_teacher'),
                default => '',
            }]);
            $option = new \ilCheckboxOption(Html::e($c['title']), (string) $objId, Html::e(implode(' · ', $info)));
            $option->setDisabled(!$c['teachers']);
            $group->addOption($option);
        }
        $form->addItem($group);
        if ($selectable) {
            $form->addCommandButton('askClasses', $this->txt('tcd_cls_ask'));
        }
        return $form;
    }

    // ---------------------------------------------------------------------
    // Actions
    // ---------------------------------------------------------------------

    private function ask(): string
    {
        if (!$this->isPost()) {
            $this->dic->ctrl()->redirect($this->gui, 'dayClasses');
        }
        $form = $this->form();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($form);
        }
        $candidates = $this->candidates();
        $ids = array_filter(
            array_map('intval', (array) $form->getInput(self::POST_CLASSES)),
            static fn(int $id): bool => isset($candidates[$id]) && $candidates[$id]['teachers']
        );
        $this->askAll(array_values($ids));
    }

    private function askAgain(): never
    {
        $objId = $this->requestedClass();
        $c = $this->classes->get($this->entryId, $objId);
        $this->askAll($c !== null && $c['state'] !== DayClasses::ACCEPTED ? [$objId] : []);
    }

    /** @param list<int> $objIds */
    private function askAll(array $objIds): never
    {
        $userId = (int) $this->dic->user()->getId();
        $mailer = new ConsentMailer($this->plugin);
        $joined = [];
        $asked = [];
        $failed = [];
        foreach ($objIds as $objId) {
            $title = \ilObjSchoolAdministration::lookupClassTitle($objId);
            if (Staff::isClassTeacher($objId, $userId)) {
                $this->classes->ask($this->entryId, $objId, $userId, true);
                $joined[] = $title;
            } elseif ($mailer->send($this->gui->getEntry(), $objId, $userId)) {
                $this->classes->ask($this->entryId, $objId, $userId, false);
                $asked[] = $title;
            } else {
                $failed[] = $title;
            }
        }
        $texts = [];
        if ($asked !== []) {
            $texts[] = sprintf($this->txt(Demo::isDemo($this->gui->getEntry()->objId) ? 'tcd_cls_asked_demo' : 'tcd_cls_asked'), implode(', ', $asked));
        }
        if ($joined !== []) {
            $texts[] = sprintf($this->txt('tcd_cls_joined'), implode(', ', $joined));
        }
        if ($texts !== []) {
            $this->message('success', implode(' ', $texts));
        }
        if ($failed !== []) {
            $this->message('failure', sprintf($this->txt('tcd_cls_failed'), implode(', ', $failed)));
        }
        $this->dic->ctrl()->redirect($this->gui, 'dayClasses');
    }

    private function confirmDrop(): string
    {
        $objId = $this->requestedClass();
        $c = $this->classes->get($this->entryId, $objId);
        if ($c === null) {
            $this->dic->ctrl()->redirect($this->gui, 'dayClasses');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'dropClass'));
        $confirm->setHeaderText($this->txt($c['state'] === DayClasses::ACCEPTED ? 'tcd_cls_drop_ask' : 'tcd_cls_drop_ask_open'));
        $confirm->addItem(self::PARAM_CLASS, (string) $objId, $this->e(\ilObjSchoolAdministration::lookupClassTitle($objId)));
        $confirm->setConfirm($this->txt('tcd_cls_drop'), 'dropClass');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'dayClasses');
        return $confirm->getHTML();
    }

    private function drop(): never
    {
        $objId = $this->requestedClass();
        if ($this->isPost() && $this->classes->get($this->entryId, $objId) !== null) {
            $this->classes->remove($this->entryId, $objId);
            $this->message('success', sprintf($this->txt('tcd_cls_dropped'), \ilObjSchoolAdministration::lookupClassTitle($objId)));
        }
        $this->dic->ctrl()->redirect($this->gui, 'dayClasses');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function requestedClass(): int
    {
        $wrapper = $this->dic->http()->wrapper();
        $int = $this->dic->refinery()->kindlyTo()->int();
        return match (true) {
            $wrapper->post()->has(self::PARAM_CLASS) => $wrapper->post()->retrieve(self::PARAM_CLASS, $int),
            $wrapper->query()->has(self::PARAM_CLASS) => $wrapper->query()->retrieve(self::PARAM_CLASS, $int),
            default => 0,
        };
    }

    private function isPost(): bool
    {
        return strtoupper($this->dic->http()->request()->getMethod()) === 'POST';
    }

    private function link(string $command, int $objId = 0): string
    {
        $ctrl = $this->dic->ctrl();
        if ($objId > 0) {
            $ctrl->setParameter($this->gui, self::PARAM_CLASS, $objId);
        }
        $link = $ctrl->getLinkTarget($this->gui, $command);
        $ctrl->setParameter($this->gui, self::PARAM_CLASS, null);
        return $link;
    }

    private function message(string $type, string $text): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $this->e($text), true);
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
