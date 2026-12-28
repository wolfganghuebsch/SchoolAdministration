<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\DayGaps;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\EntryTemplates;
use SchoolAdministration\School\GapCheck;
use SchoolAdministration\School\Gui\ClassListsTab;
use SchoolAdministration\School\Gui\CompaniesTab;
use SchoolAdministration\School\Gui\GapsTab;
use SchoolAdministration\School\Gui\ParentsTab;
use SchoolAdministration\School\SchoolAccess;

/**
 * "2. Data › Find gaps" (user decision 2026-12-25): the page of the tab
 * "Schüler*innen" inside the consultation day, only with the fields this
 * day needs. "Open" shows the single view of the student or company here
 * too, so nobody leaves the day. The commands are the ones of the object
 * (ilSchoolAdministrationManageGUI); their lists lead back to the gaps.
 */
final class DayGapsGui
{
    public const COMMANDS = [
        'gaps_show', 'gaps_take', 'gaps_takeAll', 'gaps_hide', 'gaps_unhide',
        'classes_show', 'classes_edit', 'classes_save', 'classes_saveNext',
        'companies_show', 'companies_edit', 'companies_save', 'companies_saveNext', 'companies_salutations',
        'parents_show', 'parents_edit', 'parents_save', 'parents_saveNext',
    ];

    private \ILIAS\DI\Container $dic;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
    }

    /**
     * Not on a locked day and not on a day with a list of the old upload
     * (changes of the student data do not reach them), and only for who
     * may change the student data of the object.
     */
    public function isAvailable(): bool
    {
        $entry = $this->gui->getEntry();
        return !DayLock::lockedQuietly($entry->id)
            && (new SchoolSource($this->dic->database()))->isSchoolDay($entry->id)
            && SchoolAccess::mayAdminister($this->gui->getRefId(), (int) $this->dic->user()->getId());
    }

    public function execute(string $command): string
    {
        if (!$this->isAvailable()) {
            $this->dic->ctrl()->redirect($this->gui, 'sources');
        }
        [$tab, $action] = explode('_', $command, 2);
        if ($tab !== 'gaps' && $action === 'show') {
            // the lists of the object are not part of the day
            $this->dic->ctrl()->redirect($this->gui, 'gaps_show');
        }
        return match ($tab) {
            'classes' => (new ClassListsTab($this->gui, $this->plugin))->execute($action),
            'companies' => (new CompaniesTab($this->gui, $this->plugin))->execute($action),
            'parents' => (new ParentsTab($this->gui, $this->plugin))->execute($action),
            default => $this->tab()->execute($action)
                // trainers without a known salutation: chosen here once (user decision 2026-12-27)
                . ($action === 'show' && !$this->forParents() ? (new CompaniesTab($this->gui, $this->plugin))->salutationBox() : '')
                . ($action === 'show' ? (new StepStatus($this->gui, $this->plugin))->next(2) : ''),
        };
    }

    private function forParents(): bool
    {
        return (new DaySettingsRepository($this->dic->database()))->get($this->gui->getEntry()->id)->forParents();
    }

    /** Hints that are not hidden. */
    public function count(): int
    {
        return $this->tab()->count();
    }

    private function tab(): GapsTab
    {
        $entryId = $this->gui->getEntry()->id;
        $s = (new DaySettingsRepository($this->dic->database()))->get($entryId);
        $inviteBy = $s->inviteBy;
        $audience = $s->audience;
        $perTrainer = (new SourceRepository($this->dic->database()))->getGroupColumn($entryId) !== SchoolSource::COMPANY;
        $columns = $inviteBy === DaySettings::BY_LETTER ? $this->templateColumns() : [];
        return (new GapsTab($this->gui, $this->plugin))->withItems(
            DayGaps::items($inviteBy, $perTrainer, $columns, $audience),
            DayGaps::required($inviteBy, $audience),
            $s->forParents() ? $this->countsForParents($audience) : null
        );
    }

    /**
     * Not the adults of a day for the parents of minors, and nothing the
     * second parent has (name, e-mail address).
     *
     * @return \Closure(array, Student): bool
     */
    private function countsForParents(string $audience): \Closure
    {
        $day = SchoolSource::dayOf($this->gui->getEntry());
        return static fn(array $f, Student $s): bool => match (SchoolSource::part($s, $audience, $day)) {
            SchoolSource::ADULT => false,
            SchoolSource::NO_PARENTS => true,
            default => $f['rule'] !== 'no_parents'
                && !($f['item'] === 'p1_email' && $f['kind'] === GapCheck::MISSING && SchoolSource::family($s)['@email'] !== ''),
        };
    }

    /** @return list<string> columns printed by the active template, [] without a readable template */
    private function templateColumns(): array
    {
        $entryId = $this->gui->getEntry()->id;
        try {
            $templates = new EntryTemplates($entryId, $this->dic->database(), $this->dic->resourceStorage());
            $template = $templates->getSelected();
            if ($template === null || !$template['available']) {
                return [];
            }
            $names = (new TemplateMerger($templates->getContent($template), $template['file_name']))->getPlaceholders();
            $columns = (new SourceRepository($this->dic->database()))->getPlaceholderMapping($entryId)->effective($names);
            return array_values(array_filter($columns, 'is_string'));
        } catch (\Throwable) {
            return [];
        }
    }
}
