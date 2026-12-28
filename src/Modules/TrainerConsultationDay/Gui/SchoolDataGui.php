<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\PlaceholderMapRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\UI\Intro;

/**
 * Step "2. Daten" of a day from the student data (user decision
 * 2026-12-17): a short summary of the students of the object, the hints
 * with a button to the sub tab "Lücken finden", and "Eine Einladung für jeden"
 * (trainer of a company or company; on a day for parents: of the minors only
 * or of all students). Same layout as the other steps:
 * status box, explanation, panels, "Weiter zu 3. Zugang ›". A day with a
 * list of the old upload only shows its numbers (nothing to change).
 */
final class SchoolDataGui
{
    public const COMMANDS = ['saveLetterGroup'];

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->entryId = $gui->getEntry()->id;
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'saveLetterGroup' => $this->saveGroup(),
            default => $this->show(),
        };
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    /** Link into the tab "Schüler*innen" of the object (only to upload the first list). */
    private function studentsLink(string $command): string
    {
        return \SchoolAdministration\School\Gui\ReturnTo::link($this->gui, $command, 'sources');
    }

    private function show(?\ilPropertyFormGUI $form = null): string
    {
        $status = new StepStatus($this->gui, $this->plugin);
        if (!$this->isSchoolDay()) {
            return $status->box(2, 'sources')
                . $this->render($this->ui->messageBox()->info($this->txt('tcd_old_list')))
                . $this->render($this->ui->panel()->standard($this->txt('tcd_school_data'), $this->ui->legacy(
                    '<p><strong>' . $this->e($this->countLine((new SourceRepository($this->dic->database()))->getTrainees($this->entryId))) . '</strong></p>'
                )))
                . $status->next(2);
        }
        $html = $status->box(2, 'sources') . Intro::html($this->plugin, 'tcd_school_info');
        $html .= $this->render($this->ui->panel()->standard($this->txt('tcd_school_data'), $this->ui->legacy($this->summary() . $this->leftOut())));
        $html .= $this->render($this->ui->panel()->standard($this->txt('tcd_school_group'), $this->ui->legacy(($form ?? $this->form())->getHTML())));
        return $html . $status->next(2);
    }

    /** Parents only: who gets no invitation and why ('' if everybody does). */
    private function leftOut(): string
    {
        if (!$this->settings()->forParents() || DayLock::lockedQuietly($this->entryId)) {
            return '';
        }
        $lines = [];
        foreach ((new SchoolSource($this->dic->database()))->leftOut($this->gui->getEntry()) as $why => $count) {
            if ($count > 0) {
                $lines[] = $this->e(sprintf($this->txt('tcd_who_out_' . $why), $count));
            }
        }
        return $lines === [] ? '' : $this->render($this->ui->listing()->unordered($lines));
    }

    private function settings(): DaySettings
    {
        return (new DaySettingsRepository($this->dic->database()))->get($this->entryId);
    }

    private function summary(): string
    {
        $entry = $this->gui->getEntry();
        $trainees = (new SourceRepository($this->dic->database()))->getTrainees($this->entryId);
        if ($trainees === []) {
            return $this->render($this->ui->messageBox()->info($this->txt('tcd_school_none'))->withButtons([
                $this->ui->button()->primary($this->txt('tcd_school_upload'), $this->studentsLink('classes_upload')),
            ]));
        }
        $line = $this->countLine($trainees);
        $html = $this->classes($entry)
            . '<p><strong>' . $this->e($line) . '</strong></p>';
        $gapsGui = new DayGapsGui($this->gui, $this->plugin);
        $gaps = $gapsGui->isAvailable() ? $gapsGui->count() : 0;
        if ($gaps > 0) {
            $html .= $this->render($this->ui->messageBox()->info(sprintf($this->txt('tcd_school_gaps'), $gaps))->withButtons([
                $this->ui->button()->standard($this->txt('mng_sub_gaps'), $this->dic->ctrl()->getLinkTarget($this->gui, 'gaps_show')),
            ]));
        }
        return $html;
    }

    /** "Aus der Gruppe …", with other classes (user decision 2026-12-26) one line each. */
    private function classes(\SchoolAdministration\Hub\Entry $entry): string
    {
        $db = $this->dic->database();
        $title = \ilObjSchoolAdministration::lookupClassTitle($entry->objId);
        $others = (new DayClasses($db))->byEntry($entry->id);
        if ($others === []) {
            return '<p>' . $this->e(sprintf($this->txt('tcd_school_from'), $title)) . '</p>';
        }
        // a locked day keeps the state of sending: no numbers of today
        $locked = DayLock::lockedQuietly($entry->id);
        $count = fn(int $objId): string => sprintf($this->txt('tcd_cls_students'), count((new ClassData($db, $objId))->students()));
        $lines = [$this->e($title . ($locked ? '' : ': ' . $count($entry->objId)))];
        $s = $this->settings();
        foreach ($others as $objId => $c) {
            $name = \ilObjSchoolAdministration::lookupClassTitle($objId);
            if ($c['state'] !== DayClasses::ACCEPTED) {
                $lines[] = $this->e($name . ': ' . $this->txt('tcd_cls_short_' . $c['state']));
                continue;
            }
            $missing = $locked ? 0 : DayClasses::incomplete((new ClassData($db, $objId))->students(), $s->inviteBy, $s->audience, SchoolSource::dayOf($entry));
            $lines[] = $this->e($name . ($locked ? '' : ': ' . $count($objId)) . ($missing > 0 ? '. ' . sprintf($this->txt('tcd_cls_missing'), $missing) : ''));
        }
        return $this->render($this->ui->listing()->unordered($lines));
    }

    private function isSchoolDay(): bool
    {
        return (new SchoolSource($this->dic->database()))->isSchoolDay($this->entryId);
    }

    /** @param list<\SchoolAdministration\Recipients\Trainee> $trainees */
    private function countLine(array $trainees): string
    {
        $recipients = (new RecipientGrouper())->group($trainees, (new SourceRepository($this->dic->database()))->getGroupColumn($this->entryId));
        $companies = [];
        $withoutMail = 0;
        foreach ($recipients as $r) {
            $companies[mb_strtolower(trim($r->get(\SchoolAdministration\Import\StandardField::COMPANY->value)))] = true;
            if (trim($r->get(\SchoolAdministration\Import\StandardField::TRAINER_EMAIL->value)) === '') {
                $withoutMail++;
            }
        }
        unset($companies['']);
        return sprintf($this->txt('tcd_school_counts'), count($trainees), count($companies), count($recipients), $withoutMail);
    }

    /** What can be chosen in this step: the parents of whom, or one invitation per trainer or company. */
    private function form(): \ilPropertyFormGUI
    {
        return $this->settings()->forParents() ? $this->parentsForm() : $this->groupForm();
    }

    private function parentsForm(): \ilPropertyFormGUI
    {
        $radio = new \ilRadioGroupInputGUI($this->txt('tcd_school_group_label'), 'letter_group');
        $radio->addOption(new \ilRadioOption($this->txt('tcd_who_minors'), Audience::PARENTS, $this->txt('tcd_who_minors_info')));
        $radio->addOption(new \ilRadioOption($this->txt('tcd_who_everybody'), Audience::PARENTS_ALL, $this->txt('tcd_who_everybody_info')));
        $radio->setValue($this->settings()->audience);
        return $this->choiceForm($radio);
    }

    private function groupForm(): \ilPropertyFormGUI
    {
        $radio = new \ilRadioGroupInputGUI($this->txt('tcd_school_group_label'), 'letter_group');
        $radio->addOption(new \ilRadioOption($this->txt('tcd_school_group_trainer'), SchoolSource::LETTER_TO, $this->txt('tcd_school_group_trainer_info')));
        $radio->addOption(new \ilRadioOption($this->txt('tcd_school_group_company'), SchoolSource::COMPANY, $this->txt('tcd_school_group_company_info')));
        $current = (new PlaceholderMapRepository($this->dic->database()))->get($this->entryId)['group'];
        $radio->setValue($current === SchoolSource::COMPANY ? SchoolSource::COMPANY : SchoolSource::LETTER_TO);
        return $this->choiceForm($radio);
    }

    private function choiceForm(\ilRadioGroupInputGUI $radio): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'saveLetterGroup'));
        $locked = DayLock::lockedQuietly($this->entryId);
        $radio->setDisabled($locked);
        $form->addItem($radio);
        if (!$locked) {
            $form->addCommandButton('saveLetterGroup', $this->dic->language()->txt('save'));
        }
        return $form;
    }

    private function saveGroup(): string
    {
        if (!$this->isSchoolDay()) {
            return $this->show();
        }
        $form = $this->form();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->show($form);
        }
        $s = $this->settings();
        if ($s->forParents()) {
            // the next page reads the students anew; other invitations make the accounts outdated
            $s->audience = (string) $form->getInput('letter_group') === Audience::PARENTS_ALL ? Audience::PARENTS_ALL : Audience::PARENTS;
            (new DaySettingsRepository($this->dic->database()))->save($s);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('tcd_school_group_saved'), true);
            $this->dic->ctrl()->redirect($this->gui, 'sources');
        }
        $group = (string) $form->getInput('letter_group') === SchoolSource::COMPANY ? SchoolSource::COMPANY : SchoolSource::LETTER_TO;
        $repo = new PlaceholderMapRepository($this->dic->database());
        if ($repo->get($this->entryId)['group'] !== $group) {
            $repo->save($this->entryId, [], $group);
            // other letters: never used accounts are made again with "Aktualisieren" (step 3)
            AutoAccess::markOutdatedQuietly($this->gui->getEntry());
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->txt('tcd_school_group_saved'), true);
        $this->dic->ctrl()->redirect($this->gui, 'sources');
    }
}
