<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Hub\ClassGroups\ClassGroupsGui;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookedChange;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Import\StandardField;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\MailDefaults;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\ReminderMerge;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\NeutralSalutation;
use SchoolAdministration\Hub\EventDate;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Management pages of a consultation day: step "1. Date" (invitation by
 * letter or e-mail, date, times, length of a conversation, one form per team),
 * "Advanced › Mails", and the forwarding to the letters (step "4. Letter",
 * LettersGui) and the class groups (Advanced). The module tells the entry
 * GUI the tab and sub tab of each command (see getSubTabId()); the entry
 * GUI checks "write".
 */
final class SettingsGui
{
    public const COMMANDS = [
        'settings', 'saveDay', 'saveRooms',
        'teams', 'addTeam', 'editTeam', 'saveTeam', 'saveTeams', 'saveTeamsNext', 'saveTeamsClasses', 'confirmDeleteTeam', 'deleteTeam', 'moveTeamUp', 'moveTeamDown',
        'mail', 'saveMail',
        ...ReminderMailGui::COMMANDS,
        ...LettersGui::COMMANDS,
        ...ClassGroupsGui::COMMANDS,
    ];

    private const PARAM_TEAM = 'team_id';
    /** After adding or saving a team: "<team id>:added" / "<team id>:saved" (message at the team, scroll to it). */
    private const PARAM_DONE = 'xsa_team_done';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ILIAS\UI\Renderer $renderer;
    private \ilCtrlInterface $ctrl;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->renderer = $DIC->ui()->renderer();
        $this->ctrl = $DIC->ctrl();
        $this->entryId = $gui->getEntry()->id;
    }

    /** Sub tab a settings command belongs to, null if it is none. */
    public static function getSubTabId(string $command): ?string
    {
        return match (true) {
            in_array($command, ['settings', 'saveDay', 'saveRooms', 'teams', 'addTeam', 'editTeam', 'saveTeam', 'saveTeams', 'saveTeamsNext', 'saveTeamsClasses', 'confirmDeleteTeam', 'deleteTeam', 'moveTeamUp', 'moveTeamDown'], true) => 'date',
            in_array($command, ['mail', 'saveMail', ...ReminderMailGui::TEXT_COMMANDS], true) => 'mail',
            in_array($command, ReminderMailGui::SEND_COMMANDS, true) => 'overview',
            in_array($command, LettersGui::TEMPLATE_COMMANDS, true) => 'template',
            in_array($command, LettersGui::PREVIEW_COMMANDS, true) => 'preview',
            in_array($command, ClassGroupsGui::COMMANDS, true) => 'classes',
            default => null,
        };
    }

    public function execute(string $command): string
    {
        if (in_array($command, LettersGui::COMMANDS, true)) {
            return (new LettersGui($this->gui, $this->plugin))->execute($command);
        }
        if (in_array($command, ClassGroupsGui::COMMANDS, true)) {
            return (new StepStatus($this->gui, $this->plugin))->lockBox() . (new ClassGroupsGui($this->gui))->execute($command);
        }
        if (in_array($command, ReminderMailGui::SEND_COMMANDS, true)) {
            return (new ReminderMailGui($this->gui, $this->plugin))->execute($command);
        }
        return match ($command) {
            // old pages of the teams: all teams are on step "1. Date" now
            'teams', 'editTeam', 'moveTeamUp', 'moveTeamDown' => $this->redirect('settings'),
            'addTeam' => $this->saveTeams('add'),
            'saveTeamsNext' => $this->saveTeams('next'),
            'saveTeamsClasses' => $this->saveTeams('classes'),
            // one form for date, times and teams
            'saveDay', 'saveTeams', 'saveTeam' => $this->saveTeams('save'),
            // the only change of step 1 on a locked day
            'saveRooms' => $this->saveRooms(),
            'confirmDeleteTeam' => $this->confirmDeleteTeam(),
            'deleteTeam' => $this->deleteTeam(),
            'mail' => $this->showMail(),
            'saveMail' => $this->saveMail(),
            'reminderText' => $this->showReminderText(),
            'saveReminderText' => $this->saveReminderText(),
            'previewReminderText' => $this->previewReminderText(),
            default => $this->showDay(),
        };
    }

    // ---------------------------------------------------------------------
    // Step "1. Date": date form, one form per team
    // ---------------------------------------------------------------------

    /** Lengths of a conversation offered (minutes); a stored other value stays selectable. */
    private const SLOT_OPTIONS = [10, 15, 20, 30];
    /** Times offered for start and end: 06:00 to 21:00 in steps of 15 minutes (a stored other value stays selectable). */
    private const TIME_FIRST = 6 * 60;
    private const TIME_LAST = 21 * 60;
    private const TIME_STEP = 15;

    /** Post variable of the "Remove" button of a team (value: team id). */
    private const POST_REMOVE = 'xsa_remove_team';
    /** Set once the question about booked appointments was answered with "save anyway". */
    private const POST_BOOKED_OK = 'xsa_booked_ok';
    /** Id of the form of step 1 ("form_<id>" in the page). */
    private const STEP_FORM = 'xsa_step1_form';

    /**
     * Step "1. Date": what is still missing, then ONE form with the
     * date, the times and all teams (one section per team). Every button
     * saves everything ("Save", "Save and add another team", "Remove",
     * "Go to 2. Data ›"), so nothing typed gets lost and the date is never
     * left behind. Legacy property form, because the user autocomplete of
     * the teachers (ilRepositorySearchGUI, as in core) is only available there.
     */
    private function showDay(?\ilPropertyFormGUI $form = null): string
    {
        $status = new StepStatus($this->gui, $this->plugin);
        if ($this->locked()) {
            return $status->box(1, 'settings') . $this->roomForm()->getHTML() . $status->next(1);
        }
        $s = $this->settings();
        [$doneId, $doneKind] = $this->done();
        if ($doneKind === 'added') {
            // a new team: its name field, ready to type
            $this->dic->ui()->mainTemplate()->addOnLoadCode($this->scrollCode('name_' . $doneId, true));
        }
        // "Go to 2. Data ›": the one primary button below the form; it submits
        // the form (saves silently) and moves on. Plain HTML "form" attribute:
        // a legacy form has no primary button.
        // without a team the empty state says it
        $hasTeams = $this->teams()->getByEntry($this->entryId) !== [];
        $html = ($hasTeams ? $status->box(1, 'settings') : '')
            . '<p>' . $this->e(sprintf($this->txt('tcd_set_summary'), $s->start, $s->end, $s->slotMinutes, $s->getSlotCount())) . '</p>'
            . ($form ?? $this->stepForm())->getHTML();
        if (!StepStatus::canLeaveStep1($this->teams()->getByEntry($this->entryId))) {
            // without a team there are no appointments: the button stays visible, but unavailable
            $next = $this->render($this->ui->button()->primary($status->nextLabel(1), '')->withUnavailableAction());
            return $html . '<p>' . $next . '</p><p>' . $this->e($this->txt('tcd_team_first')) . '</p>';
        }
        return $html
            . '<p><button type="submit" class="btn btn-primary" form="form_' . self::STEP_FORM . '" name="cmd[saveTeamsNext]">'
            . $this->e($status->nextLabel(1)) . '</button></p>'
            . Intro::compose($this->plugin, '', Intro::more($this->plugin, 'tcd_step1'), 'step1');
    }

    /** Step 1 of a locked day: date, times and teams to read, only the rooms can be changed. */
    private function roomForm(): \ilPropertyFormGUI
    {
        $s = $this->settings();
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveRooms'));
        $form->setShowTopButtons(false);
        $day = new \ilNonEditableValueGUI($this->txt('event_date'));
        $stored = EventDate::normalize($this->gui->getEntry()->eventDate);
        $day->setValue($stored !== null ? date('d.m.Y', (int) strtotime($stored)) : '–');
        $day->setInfo(sprintf($this->txt('tcd_set_summary'), $s->start, $s->end, $s->slotMinutes, $s->getSlotCount()));
        $form->addItem($day);
        $dayClasses = new DayClassesGui($this->gui, $this->plugin);
        if ($dayClasses->isAvailable()) {
            $classes = new \ilNonEditableValueGUI($this->txt('tcd_cls_classes'));
            $classes->setValue($dayClasses->line());
            $form->addItem($classes);
        }
        $teams = $this->teams()->getByEntry($this->entryId);
        if ($teams === []) {
            return $form;
        }
        $heading = new \ilFormSectionHeaderGUI();
        $heading->setTitle($this->txt('lock_rooms'));
        $heading->setInfo($this->txt((new LettersGui($this->gui, $this->plugin))->printsRooms() ? 'lock_rooms_in_letter' : 'lock_rooms_info'));
        $form->addItem($heading);
        $text = new TeamText($this->plugin);
        foreach ($teams as $index => $team) {
            $room = new \ilTextInputGUI($text->shortLabel($team, $index + 1), 'room_' . $team->id);
            $room->setInfo(implode(', ', $text->teachers($team)));
            $room->setMaxLength(255);
            $room->setRequired(true);
            $room->setValue($team->room);
            $form->addItem($room);
        }
        $form->addCommandButton('saveRooms', $this->lng('save'));
        return $form;
    }

    private function saveRooms(): string
    {
        if (!$this->locked() || $this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('settings');
        }
        $form = $this->roomForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $status = new StepStatus($this->gui, $this->plugin);
            return $status->box(1, 'settings') . $form->getHTML() . $status->next(1);
        }
        foreach ($this->teams()->getByEntry($this->entryId) as $team) {
            $team->room = trim((string) $form->getInput('room_' . $team->id));
            $this->teams()->save($team);
        }
        // the booking list names the room too
        try {
            (new BookingSetupGui($this->gui, $this->plugin))->rewriteSlotTexts();
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa rooms in the booking list: ' . $e->getMessage());
        }
        $this->saved('settings');
    }

    /**
     * Companies or parents can only be changed until the access is set up
     * (group, role and accounts are for one of them), never on a day with a
     * list of the old upload: that one has companies.
     */
    private function audienceFixed(): bool
    {
        $db = $this->dic->database();
        return $this->locked()
            || (new BookingSetupRepository($db))->get($this->entryId)->grpRefId > 0
            || (new AccountRepository($db))->byEntry($this->entryId) !== []
            || !(new SchoolSource($db))->isSchoolDay($this->entryId);
    }

    private function locked(): bool
    {
        return DayLock::lockedQuietly($this->entryId);
    }

    private function stepForm(): \ilPropertyFormGUI
    {
        $s = $this->settings();
        $form = new \ilPropertyFormGUI();
        $form->setId(self::STEP_FORM);
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveTeams'));
        // buttons on top too: Enter in a field triggers the first one, "Save"
        $form->setShowTopButtons(true);

        $day = new \ilFormSectionHeaderGUI();
        $day->setTitle($this->txt('tcd_sub_date'));
        $form->addItem($day);

        $date = new \ilDateTimeInputGUI($this->txt('event_date'), 'event_date');
        $date->setRequired(true);
        $date->setShowTime(false);
        $stored = EventDate::normalize($this->gui->getEntry()->eventDate);
        if ($stored !== null) {
            $date->setDate(new \ilDate($stored, IL_CAL_DATE));
        }
        $form->addItem($date);

        $form->addItem($this->timeSelect('start', $this->txt('tcd_set_start'), $s->start));
        $form->addItem($this->timeSelect('end', $this->txt('tcd_set_end'), $s->end));

        $minutes = self::SLOT_OPTIONS;
        if (!in_array($s->slotMinutes, $minutes, true)) {
            $minutes[] = $s->slotMinutes;
            sort($minutes);
        }
        $slot = new \ilSelectInputGUI($this->txt('tcd_set_slot'), 'slot');
        $slot->setRequired(true);
        $slot->setOptions(array_combine(
            array_map('strval', $minutes),
            array_map(fn(int $m) => sprintf($this->txt('tcd_set_slot_minutes'), $m), $minutes)
        ));
        $slot->setValue((string) $s->slotMinutes);
        $form->addItem($slot);

        // companies or parents (user decision 2026-12-27)
        $fixed = $this->audienceFixed();
        $who = new \ilRadioGroupInputGUI($this->txt('tcd_invite_who'), 'audience');
        foreach ([Audience::COMPANIES => 'companies', Audience::PARENTS => 'families'] as $value => $key) {
            $who->addOption(new \ilRadioOption($this->txt('tcd_who_' . $key), $value, $this->txt('tcd_who_' . $key . '_info')));
        }
        $who->setValue($s->forParents() ? Audience::PARENTS : Audience::COMPANIES);
        $who->setDisabled($fixed);
        if ($fixed) {
            $who->setInfo($this->txt('tcd_who_fixed'));
        }
        $form->addItem($who);

        $invite = new \ilRadioGroupInputGUI($this->txt('tcd_invite_by'), 'invite_by');
        foreach ([DaySettings::BY_LETTER, DaySettings::BY_MAIL] as $way) {
            $invite->addOption(new \ilRadioOption($this->txt('tcd_invite_by_' . $way), $way, $this->txt('tcd_invite_by_' . $way . '_info')));
        }
        $invite->setValue($s->inviteBy);
        $form->addItem($invite);

        // other classes (user decision 2026-12-26); the button saves the form first
        $dayClasses = new DayClassesGui($this->gui, $this->plugin);
        if ($dayClasses->isAvailable()) {
            $classes = new \ilCustomInputGUI($this->txt('tcd_cls_classes'), 'day_classes');
            $classes->setHtml('<p>' . $this->e($dayClasses->line()) . '</p><button type="submit" class="btn btn-default" name="cmd[saveTeamsClasses]">'
                . $this->e($this->txt('tcd_cls_open')) . '</button>');
            $classes->setInfo($this->txt('tcd_cls_open_info'));
            $form->addItem($classes);
        }

        $teams = $this->teams()->getByEntry($this->entryId);
        $heading = new \ilFormSectionHeaderGUI();
        $heading->setTitle($this->txt('tcd_set_teams'));
        $heading->setInfo($this->txt('tcd_teams_info'));
        $form->addItem($heading);
        if ($teams === []) {
            $form->addItem($this->emptyTeams());
        }
        $classOptions = $this->classNames(array_merge([], ...array_map(static fn(Team $t) => $t->classes, $teams)));
        $text = new TeamText($this->plugin);
        foreach ($teams as $index => $team) {
            $this->addTeamItems($form, $team, $text->shortLabel($team, $index + 1), $classOptions);
        }
        $form->addCommandButton('saveTeams', $this->lng('save'));
        if ($teams !== []) {
            // without a team "Add team" is in the box of the empty state
            $form->addCommandButton('addTeam', $this->txt('tcd_team_save_add'));
        }
        return $form;
    }

    /**
     * Empty state of the teams: one core info box with "Add team" inside.
     * A button of a MessageBox is a plain UI button that cannot submit a
     * form by itself; inside the form it is a <button> (submit), and its
     * on-load code adds the command "addTeam", so date and times are saved
     * together with the new team (nothing typed gets lost).
     */
    private function emptyTeams(): \ilCustomInputGUI
    {
        $formId = 'form_' . self::STEP_FORM;
        $button = $this->ui->button()->standard($this->txt('tcd_team_add'), '')->withOnLoadCode(
            static fn(string $id) => "document.getElementById('" . $id . "').addEventListener('click', function (e) {"
                . " e.preventDefault(); var f = document.getElementById('" . $formId . "');"
                . " var c = document.createElement('input'); c.type = 'hidden'; c.name = 'cmd[addTeam]'; c.value = '1';"
                . ' f.appendChild(c); f.submit(); });'
        );
        $box = new \ilCustomInputGUI('', 'teams_none');
        $box->setHtml($this->render($this->ui->messageBox()->info($this->e($this->txt('tcd_team_none')))->withButtons([$button])));
        return $box;
    }

    private function timeSelect(string $postVar, string $label, string $value): \ilSelectInputGUI
    {
        $options = [];
        for ($m = self::TIME_FIRST; $m <= self::TIME_LAST; $m += self::TIME_STEP) {
            $time = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            $options[$time] = $time;
        }
        $options[$value] = $value;
        ksort($options);
        $select = new \ilSelectInputGUI($label, $postVar);
        $select->setRequired(true);
        $select->setOptions($options);
        $select->setValue($value);
        return $select;
    }

    /** @param list<string> $classOptions */
    private function addTeamItems(\ilPropertyFormGUI $form, Team $team, string $title, array $classOptions): void
    {
        $id = $team->id;
        $section = new \ilFormSectionHeaderGUI();
        $section->setTitle($title);
        $form->addItem($section);

        $name = new \ilTextInputGUI($this->txt('tcd_team_name'), 'name_' . $id);
        $name->setInfo($this->txt('tcd_team_name_info'));
        $name->setMaxLength(255);
        $name->setRequired(true);
        $name->setValue($team->name);
        $form->addItem($name);

        $room = new \ilTextInputGUI($this->txt('tcd_team_room'), 'room_' . $id);
        $room->setInfo($this->txt('tcd_team_room_info'));
        $room->setMaxLength(255);
        // required: the room is in the booking view and every booking mail
        $room->setRequired(true);
        $room->setValue($team->room);
        $form->addItem($room);

        $teachers = new \ilTextInputGUI($this->txt('tcd_team_teachers'), 'teachers_' . $id);
        $teachers->setInfo($this->txt('tcd_team_teachers_info'));
        $teachers->setMulti(true);
        $teachers->setDataSource($this->ctrl->getLinkTargetByClass(
            [\ilSchoolAdministrationEntryGUI::class, \ilRepositorySearchGUI::class],
            'doUserAutoComplete',
            '',
            true
        ));
        $values = [
            ...array_values(array_filter(array_map(static fn(int $u) => (string) \ilObjUser::_lookupLogin($u), $team->userIds), 'strlen')),
            ...$team->plainNames(),
        ];
        $teachers->setValue($values === [] ? [''] : $values);
        $form->addItem($teachers);

        if ($classOptions !== []) {
            $classes = new \ilCheckboxGroupInputGUI($this->txt('tcd_team_classes'), 'classes_' . $id);
            $classes->setInfo($this->txt('tcd_team_classes_info'));
            foreach ($classOptions as $class) {
                $classes->addOption(new \ilCheckboxOption($class, $class));
            }
            $classes->setValue($team->classes);
            $form->addItem($classes);
        } else {
            $none = new \ilNonEditableValueGUI($this->txt('tcd_team_classes'), 'classes_none_' . $id);
            $none->setValue($this->txt('tcd_team_classes_none'));
            $none->setInfo($this->txt('tcd_team_classes_info'));
            $form->addItem($none);
        }

        // submits the whole form (saves all teams), then asks whether to remove this team
        $remove = new \ilCustomInputGUI('', 'remove_' . $id);
        $remove->setHtml('<button type="submit" class="btn btn-default" name="' . self::POST_REMOVE . '" value="' . $id . '">'
            . $this->e($this->txt('tcd_team_remove')) . '</button>');
        $form->addItem($remove);
    }

    /**
     * "Save", "Save and add another team", "Remove" and "Go to 2. Data ›":
     * the date, the times and all teams are saved first. Without a valid
     * date (or with another invalid input) nothing is saved; the form shows
     * the error with everything typed.
     *
     * @param 'save'|'add'|'next'|'classes' $then
     */
    private function saveTeams(string $then): string
    {
        // only the form posts (an old link must not save empty fields)
        if ($this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('settings');
        }
        $teams = $this->teams()->getByEntry($this->entryId);
        $form = $this->stepForm();
        $valid = $form->checkInput();
        $date = $this->postedDate($form);
        if ($date === null) {
            // our own clear text instead of the core text about start and end dates
            $form->getItemByPostVar('event_date')->setAlert($this->txt('event_date_missing'));
            $valid = false;
        }
        $start = (string) $form->getInput('start');
        $end = (string) $form->getInput('end');
        if ($valid && DaySettings::toMinutes($end) <= DaySettings::toMinutes($start)) {
            $form->getItemByPostVar('end')->setAlert($this->txt('tcd_set_end_before_start'));
            $valid = false;
        }
        if (!$valid) {
            $form->setValuesByPost();
            $this->message('failure', $this->txt('tcd_step1_invalid'));
            return $this->showDay($form);
        }

        $entry = $this->gui->getEntry();
        $oldDate = $entry->eventDate;
        $s = $this->settings();
        $slot = max(1, (int) $form->getInput('slot'));
        $dateChanged = EventDate::normalize($oldDate) !== $date;
        $timesChanged = [$s->start, $s->end, $s->slotMinutes] !== [$start, $end, $slot];
        $otherTeachers = [];
        foreach ($teams as $team) {
            $before = clone $team;
            $this->readTeam($form, $team);
            if (BookedChange::otherTeachers($before, $team)) {
                $otherTeachers[] = $team->id;
            }
        }
        if (!$this->dic->http()->wrapper()->post()->has(self::POST_BOOKED_OK)) {
            $question = $this->askBooked($then, $teams, $dateChanged, $timesChanged, $otherTeachers);
            if ($question !== '') {
                return $question;
            }
        }

        $entry->eventDate = $date;
        (new EntryRepository($this->dic->database()))->update($entry);
        $s->start = $start;
        $s->end = $end;
        $s->slotMinutes = $slot;
        $s->inviteBy = DaySettings::inviteBy((string) $form->getInput('invite_by'));
        $audience = Audience::normalize((string) $form->getInput('audience'));
        if (!$this->audienceFixed() && Audience::isParents($audience) !== $s->forParents()) {
            $s->audience = $audience;
            // the template was chosen for the others
            $s->templateSel = '';
        }
        $this->repo()->save($s);
        foreach ($teams as $team) {
            $this->teams()->save($team);
        }
        if ($dateChanged) {
            (new BookingSetupGui($this->gui, $this->plugin))->moveDate($oldDate);
        }

        $post = $this->dic->http()->wrapper()->post();
        $remove = $post->has(self::POST_REMOVE) ? $post->retrieve(self::POST_REMOVE, $this->dic->refinery()->kindlyTo()->int()) : 0;
        if ($remove > 0 && $this->teams()->get($remove, $this->entryId) !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM_TEAM, $remove);
            $this->redirect('confirmDeleteTeam');
        }
        if ($then === 'classes') {
            $this->redirect('dayClasses');
        }
        if ($then === 'next') {
            if (!StepStatus::canLeaveStep1($this->teams()->getByEntry($this->entryId))) {
                // saved, but without a team there is nothing to go on with
                $this->redirect('settings');
            }
            // no message: "saved" belongs to step 1, not to step 2
            $this->redirect('sources');
        }
        if ($then === 'add') {
            $this->message('success', $this->txt('tcd_team_added'), true);
            $this->backToTeams($this->createTeam($teams), 'added');
        }
        $this->saved('settings');
    }

    /**
     * Booked appointments are concerned: asks once more before anything is
     * saved, with everything typed in hidden fields. '' = nothing to ask.
     *
     * @param list<Team> $teams
     * @param list<int> $otherTeachers team ids
     */
    private function askBooked(string $then, array $teams, bool $dateChanged, bool $timesChanged, array $otherTeachers): string
    {
        if (!$dateChanged && !$timesChanged && $otherTeachers === []) {
            return '';
        }
        $db = $this->dic->database();
        $setup = (new BookingSetupRepository($db))->get($this->entryId);
        $slots = (new SlotObjectRepository($db))->byEntry($this->entryId);
        $booked = [];
        foreach ($teams as $team) {
            $booked[$team->id] = count(BookingSetupService::poolOfTeam($team, $setup, $slots)?->getReservations() ?? []);
        }
        $all = $setup->poolRefId > 0 ? count(BookingPool::get($setup->poolRefId)?->getReservations() ?? []) : 0;
        $count = BookedChange::count($dateChanged || $timesChanged, $all, $booked, $otherTeachers);
        if ($count === 0) {
            return '';
        }
        $text = [sprintf($this->txt('tcd_booked_ask'), $count)];
        if ($dateChanged) {
            $text[] = $this->txt('tcd_booked_date');
        }
        if ($timesChanged) {
            $text[] = $this->txt('tcd_booked_times');
        }
        if ($otherTeachers !== []) {
            $text[] = $this->txt('tcd_booked_teachers');
        }
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveTeams'));
        $form->setShowTopButtons(false);
        $posted = (array) $this->dic->http()->request()->getParsedBody();
        unset($posted['cmd']);
        foreach (BookedChange::flatten($posted) + [self::POST_BOOKED_OK => '1'] as $name => $value) {
            // names come from the browser: only the ones of the form
            if (preg_match('/^[a-z_]+\d*(\[\d+\])*$/', $name) === 1) {
                $hidden = new \ilHiddenInputGUI($name);
                $hidden->setValue($value);
                $form->addItem($hidden);
            }
        }
        $form->addCommandButton(['add' => 'addTeam', 'next' => 'saveTeamsNext', 'classes' => 'saveTeamsClasses'][$then] ?? 'saveTeams', $this->txt('tcd_booked_save'));
        $form->addCommandButton('settings', $this->lng('cancel'));
        return $this->render($this->ui->messageBox()->confirmation($this->e(implode(' ', $text)))) . $form->getHTML();
    }

    /** The date of the form as "Y-m-d", null if empty or invalid (DE and EN user formats). */
    private function postedDate(\ilPropertyFormGUI $form): ?string
    {
        $item = $form->getItemByPostVar('event_date');
        $date = $item instanceof \ilDateTimeInputGUI ? $item->getDate() : null;
        if ($date !== null && !$date->isNull()) {
            return EventDate::normalize($date->get(IL_CAL_DATE));
        }
        return EventDate::normalize($form->getInput('event_date'));
    }

    /** Teachers: an ILIAS login (from the autocomplete) becomes the user, any other text a plain name. */
    private function readTeam(\ilPropertyFormGUI $form, Team $team): void
    {
        $id = $team->id;
        $userIds = [];
        $plain = [];
        foreach ((array) $form->getInput('teachers_' . $id) as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $usrId = (int) \ilObjUser::_lookupId($value);
            if ($usrId > 0) {
                $userIds[] = $usrId;
            } else {
                $plain[] = $value;
            }
        }
        $team->name = trim((string) $form->getInput('name_' . $id));
        $team->room = trim((string) $form->getInput('room_' . $id));
        $team->userIds = array_values(array_unique($userIds));
        $team->legacyTeachers = implode("\n", array_values(array_unique($plain)));
        if ($form->getItemByPostVar('classes_' . $id) !== null) {
            $team->classes = array_values(array_map('strval', (array) $form->getInput('classes_' . $id)));
        }
    }

    /**
     * New team "Team <n>" (first free number).
     *
     * @param list<Team> $teams
     */
    private function createTeam(array $teams): int
    {
        $names = array_map(static fn(Team $t) => mb_strtolower(trim($t->name)), $teams);
        $n = count($names) + 1;
        while (in_array(mb_strtolower($this->txt('tcd_team_word') . ' ' . $n), $names, true)) {
            $n++;
        }
        return $this->teams()->save(new Team(0, $this->entryId, $this->txt('tcd_team_word') . ' ' . $n));
    }

    /** Back to step 1; after adding, the page jumps to the name field of the new team. */
    private function backToTeams(int $teamId, string $kind): never
    {
        $this->ctrl->setParameter($this->gui, self::PARAM_DONE, $teamId . ':' . $kind);
        // no URL fragment: ILIAS corrects fragment jumps itself after loading and would undo ours
        $this->ctrl->redirect($this->gui, 'settings');
        exit;
    }

    /**
     * Scrolls to an element once the page is laid out: after the window
     * "load" event and after ILIAS' own fragment correction (Basic.js,
     * 500 ms after load). A field is focused and selected for typing.
     */
    private function scrollCode(string $elementId, bool $focus): string
    {
        $id = json_encode($elementId);
        $then = $focus ? ' el.focus({preventScroll: true}); if (el.select) { el.select(); }' : '';
        return '(function () {'
            . ' var go = function () { var el = document.getElementById(' . $id . '); if (!el) { return; }'
            . " el.scrollIntoView({block: 'center'});" . $then . ' };'
            . " var later = function () { window.setTimeout(go, 700); };"
            . " if (document.readyState === 'complete') { later(); } else { window.addEventListener('load', later); }"
            . ' })();';
    }

    /** @return array{0: int, 1: string} team id and "added"/"saved" after backToTeams(), else [0, ''] */
    private function done(): array
    {
        $query = $this->dic->http()->wrapper()->query();
        if (!$query->has(self::PARAM_DONE)) {
            return [0, ''];
        }
        [$id, $kind] = array_pad(explode(':', $query->retrieve(self::PARAM_DONE, $this->dic->refinery()->kindlyTo()->string()), 2), 2, '');
        return [(int) $id, $kind === 'added' ? 'added' : 'saved'];
    }

    /** "Remove": asks first; warns if the team already has booked appointments. */
    private function confirmDeleteTeam(): string
    {
        $team = $this->requireTeam();
        $teams = $this->teams()->getByEntry($this->entryId);
        $number = 1 + (int) array_search($team->id, array_map(static fn(Team $t) => $t->id, $teams), true);
        $text = sprintf($this->txt('tcd_team_confirm_delete'), (new TeamText($this->plugin))->label($team, $number));
        $setup = (new BookingSetupRepository($this->dic->database()))->get($this->entryId);
        $slots = (new \SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository($this->dic->database()))->byEntry($this->entryId);
        $booked = count(BookingSetupService::poolOfTeam($team, $setup, $slots)?->getReservations() ?? []);
        if ($booked > 0) {
            $text .= ' ' . sprintf($this->txt('tcd_team_delete_booked'), $booked);
        }
        $this->ctrl->setParameter($this->gui, self::PARAM_TEAM, $team->id);
        $form = $this->form('deleteTeam', [])->withSubmitLabel($this->txt('tcd_team_remove'));
        $this->ctrl->setParameter($this->gui, self::PARAM_TEAM, null);
        return $this->render($this->ui->messageBox()->confirmation($this->e($text)))
            . $this->render($form)
            . $this->render($this->ui->button()->standard($this->lng('cancel'), $this->link('settings')));
    }

    private function deleteTeam(): string
    {
        $team = $this->requireTeam();
        $this->teams()->delete($team->id, $this->entryId);
        $this->message('success', $this->txt('tcd_team_deleted'), true);
        $this->redirect('settings');
    }

    private function teamId(): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has(self::PARAM_TEAM)
            ? $query->retrieve(self::PARAM_TEAM, $this->dic->refinery()->kindlyTo()->int())
            : 0;
    }

    private function requireTeam(): Team
    {
        $team = $this->teams()->get($this->teamId(), $this->entryId);
        if ($team === null) {
            $this->message('failure', $this->txt('tcd_team_not_found'), true);
            $this->redirect('settings');
        }
        return $team;
    }

    // ---------------------------------------------------------------------
    // Mail
    // ---------------------------------------------------------------------

    private function mailForm(): StandardForm
    {
        $s = $this->settings();
        $field = $this->ui->input()->field();
        $refinery = $this->dic->refinery();
        $email = $refinery->custom()->constraint(
            static fn($value) => DaySettings::isValidEmail(trim((string) $value)),
            $this->txt('tcd_mail_invalid_email')
        );
        $sections = [
            'general' => $field->section([
                'reply_to' => $field->text($this->txt('tcd_mail_reply_to'), $this->txt('tcd_mail_reply_to_info'))
                    ->withValue($s->replyTo)
                    ->withAdditionalTransformation($email),
                'sender_name' => $field->text($this->txt('tcd_mail_sender_name'), $this->txt('tcd_mail_sender_name_info'))
                    ->withValue($s->senderName),
                'salutation' => $field->text($this->txt('tcd_neutral_salutation'), sprintf(
                    $this->txt('tcd_neutral_salutation_day_info'),
                    NeutralSalutation::resolve('', NeutralSalutation::administration(), $this->txt('tcd_neutral_salutation_default'))
                ))->withMaxLength(255)->withValue($s->salutation),
                'reminder_days' => $field->numeric($this->txt('tcd_mail_reminder_days'), $this->txt('tcd_mail_reminder_days_info'))
                    ->withRequired(true)
                    ->withValue($s->reminderDays)
                    ->withAdditionalTransformation($refinery->int()->isGreaterThanOrEqual(0)),
            ], $this->txt('tcd_mail_general')),
            'notify' => $field->section([
                'book' => $field->checkbox($this->txt('tcd_notify_book'), $this->txt('tcd_notify_book_info'))->withValue($s->notifyBooking),
                'cancel' => $field->checkbox($this->txt('tcd_notify_cancel'), $this->txt('tcd_notify_cancel_info'))->withValue($s->notifyCancel),
                'copy' => $field->checkbox($this->txt('tcd_notify_copy'), $this->txt('tcd_notify_copy_info'))->withValue($s->notifyCopy),
                'owner' => $field->checkbox($this->txt('tcd_notify_owner'), $this->txt('tcd_notify_owner_info'))->withValue($s->notifyOwner),
                'remind' => $field->checkbox($this->txt('tcd_notify_remind'), $this->txt('tcd_notify_remind_info'))->withValue($s->notifyRemind),
            ], $this->txt('tcd_notify'), $this->txt('tcd_notify_info')),
        ];
        foreach (DaySettings::MAILS as $mail) {
            $sections[$mail] = $this->mailSection($s, $mail);
        }
        return $this->form('saveMail', $sections);
    }

    /** Subject and text of one mail (saved text, else the default). */
    private function mailSection(DaySettings $s, string $mail): \ILIAS\UI\Component\Input\Field\Section
    {
        $field = $this->ui->input()->field();
        return $field->section([
            'subject' => $field->text($this->txt('tcd_mail_subject'))->withRequired(true)->withMaxLength(255)
                ->withValue($s->subjects[$mail] ?? MailDefaults::text($this->plugin, $mail, 'subject', $s->inviteBy)),
            'body' => $field->textarea($this->txt('tcd_mail_body'))->withRequired(true)
                ->withValue($s->bodies[$mail] ?? MailDefaults::text($this->plugin, $mail, 'body', $s->inviteBy)),
        ], $this->txt('tcd_mail_' . $mail), $this->txt('tcd_mail_' . $mail . '_info'));
    }

    /**
     * "Edit mail text" from the overview: only the reminder mail (legacy
     * form: "Save" and "Preview"), the preview of the first mail with the
     * typed text below it (not saved), its fields, "Back to the overview".
     */
    private function reminderTextForm(): \ilPropertyFormGUI
    {
        $s = $this->settings();
        $mail = DaySettings::INVITATION;
        $this->ctrl->setParameter($this->gui, ReminderMailGui::PARAM_BACK, ReminderMailGui::backParam());
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'saveReminderText'));
        $this->ctrl->setParameter($this->gui, ReminderMailGui::PARAM_BACK, null);
        $form->setTitle($this->txt('tcd_mail_' . $mail));
        $form->setDescription($this->txt('tcd_mail_' . $mail . '_info'));
        $subject = new \ilTextInputGUI($this->txt('tcd_mail_subject'), 'subject');
        $subject->setInfo($this->txt('tcd_mail_subject_info'));
        $subject->setRequired(true);
        $subject->setMaxLength(255);
        $subject->setValue($s->subjects[$mail] ?? MailDefaults::text($this->plugin, $mail, 'subject', $s->inviteBy));
        $form->addItem($subject);
        $body = new \ilTextAreaInputGUI($this->txt('tcd_mail_body'), 'body');
        $body->setInfo($this->txt('tcd_mail_body_info'));
        $body->setRequired(true);
        $body->setRows(20);
        $body->setValue($s->bodies[$mail] ?? MailDefaults::text($this->plugin, $mail, 'body', $s->inviteBy));
        $form->addItem($body);
        $form->addCommandButton('saveReminderText', $this->lng('save'));
        $form->addCommandButton('previewReminderText', $this->txt('rem_preview_button'));
        return $form;
    }

    private function showReminderText(?\ilPropertyFormGUI $form = null, string $preview = ''): string
    {
        $back = $this->ui->button()->standard($this->txt('rem_back'), ReminderMailGui::backLink($this->gui));
        $html = ($form ?? $this->reminderTextForm())->getHTML();
        if ($preview !== '') {
            $html .= $this->render($this->ui->panel()->standard($this->txt('rem_preview'), $this->ui->legacy(
                '<p>' . $this->e($this->txt('rem_preview_unsaved')) . '</p>' . $preview
            )));
        }
        return $html . (new ReminderMailGui($this->gui, $this->plugin))->fieldList()
            . '<p>' . $this->render($back) . '</p>';
    }

    private function saveReminderText(): string
    {
        $form = $this->reminderTextForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->showReminderText($form);
        }
        $s = $this->settings();
        $s->subjects[DaySettings::INVITATION] = MailDefaults::changed($this->plugin, DaySettings::INVITATION, 'subject', $s->inviteBy, trim((string) $form->getInput('subject')));
        $s->bodies[DaySettings::INVITATION] = MailDefaults::changed($this->plugin, DaySettings::INVITATION, 'body', $s->inviteBy, (string) $form->getInput('body'));
        $this->repo()->save($s);
        $this->message('success', $this->lng('msg_obj_modified'), true);
        $this->ctrl->setParameter($this->gui, ReminderMailGui::PARAM_BACK, ReminderMailGui::backParam());
        $this->redirect('reminderText');
    }

    /** "Preview": the typed text with the data of the first mail; nothing is saved. */
    private function previewReminderText(): string
    {
        $form = $this->reminderTextForm();
        $ok = $form->checkInput();
        $form->setValuesByPost();
        if (!$ok) {
            return $this->showReminderText($form);
        }
        $preview = (new ReminderMailGui($this->gui, $this->plugin))->previewOf(
            trim((string) $form->getInput('subject')),
            str_replace("\r\n", "\n", (string) $form->getInput('body'))
        );
        return $this->showReminderText($form, $preview);
    }

    private function showMail(): string
    {
        if ($this->locked()) {
            return (new StepStatus($this->gui, $this->plugin))->lockBox() . $this->mailTexts();
        }
        return $this->render($this->mailForm()) . $this->renderPlaceholders();
    }

    /** The mails of a locked day, only to read. */
    private function mailTexts(): string
    {
        $s = $this->settings();
        $html = '';
        foreach (DaySettings::MAILS as $mail) {
            $html .= $this->render($this->ui->panel()->standard($this->txt('tcd_mail_' . $mail), $this->ui->listing()->descriptive([
                $this->txt('tcd_mail_subject') => $this->e($s->subjects[$mail] ?? MailDefaults::text($this->plugin, $mail, 'subject', $s->inviteBy)),
                $this->txt('tcd_mail_body') => nl2br($this->e($s->bodies[$mail] ?? MailDefaults::text($this->plugin, $mail, 'body', $s->inviteBy))),
            ])));
        }
        return $html;
    }

    private function saveMail(): string
    {
        $form = $this->mailForm();
        $data = $this->read($form);
        if ($data === null) {
            return $this->render($form) . $this->renderPlaceholders();
        }
        $s = $this->settings();
        $s->replyTo = trim((string) ($data['general']['reply_to'] ?? ''));
        $s->senderName = trim((string) ($data['general']['sender_name'] ?? ''));
        $s->salutation = trim((string) ($data['general']['salutation'] ?? ''));
        $s->reminderDays = (int) ($data['general']['reminder_days'] ?? DaySettings::DEFAULT_REMINDER_DAYS);
        $s->notifyBooking = (bool) ($data['notify']['book'] ?? false);
        $s->notifyCancel = (bool) ($data['notify']['cancel'] ?? false);
        $s->notifyCopy = (bool) ($data['notify']['copy'] ?? false);
        $s->notifyOwner = (bool) ($data['notify']['owner'] ?? false);
        $s->notifyRemind = (bool) ($data['notify']['remind'] ?? false);
        foreach (DaySettings::MAILS as $mail) {
            $s->subjects[$mail] = MailDefaults::changed($this->plugin, $mail, 'subject', $s->inviteBy, trim((string) $data[$mail]['subject']));
            $s->bodies[$mail] = MailDefaults::changed($this->plugin, $mail, 'body', $s->inviteBy, (string) $data[$mail]['body']);
        }
        $this->repo()->save($s);
        $this->saved('mail');
    }

    /**
     * On a day for parents [Eltern] in the place of [Betrieb].
     *
     * @param list<string> $placeholders
     * @return list<string>
     */
    private function names(array $placeholders): array
    {
        return $this->settings()->forParents()
            ? array_map(static fn(string $n): string => $n === ReminderMerge::COMPANY_NAME ? ReminderMerge::PARENTS_NAME : $n, $placeholders)
            : $placeholders;
    }

    private function renderPlaceholders(): string
    {
        $codes = static fn(array $names) => implode(' ', array_map(
            static fn($n) => '<code>[' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . ']</code>',
            $names
        ));
        // the list of placeholders visible, the explanations collapsed
        return Intro::compose(
            $this->plugin,
            '<h3>' . $this->e($this->txt('tcd_mail_placeholders')) . '</h3>'
            . '<p>' . $codes($this->names(DaySettings::MAIL_PLACEHOLDERS)) . '</p>',
            '<p>' . $this->e($this->txt('tcd_notify_details')) . '</p>'
            . '<p>' . $this->e($this->txt('ph_accounts_info')) . '</p>'
            . '<p>' . $this->e($this->txt('ph_codes_info')) . '</p>'
            . '<p>' . $this->e($this->txt('tcd_mail_booking_placeholders')) . ' ' . $codes($this->names(DaySettings::BOOKING_PLACEHOLDERS)) . '</p>'
            . '<p>' . $this->e($this->txt('tcd_mail_reminder_only')) . ' ' . $codes([DaySettings::REMINDER_LIST_PLACEHOLDER]) . '</p>'
            . '<p>' . $this->e($this->txt('tcd_mail_block_info')) . '</p>',
            'mail_placeholders'
        );
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function settings(): DaySettings
    {
        return $this->repo()->get($this->entryId);
    }

    private function repo(): DaySettingsRepository
    {
        return new DaySettingsRepository($this->dic->database());
    }

    /**
     * Classes of the trainees in the data of the entry, plus classes already
     * chosen (they stay selectable when the data changes).
     *
     * @param list<string> $chosen
     * @return list<string>
     */
    private function classNames(array $chosen): array
    {
        $names = $chosen;
        try {
            foreach ((new SourceRepository($this->dic->database()))->getTrainees($this->entryId) as $trainee) {
                $names[] = trim($trainee->get(StandardField::TRAINEE_CLASS->value));
            }
        } catch (\Throwable) {
            // no readable data: only the chosen classes
        }
        $names = array_values(array_unique(array_filter($names, 'strlen')));
        natcasesort($names);
        return array_values($names);
    }

    private function teams(): TeamRepository
    {
        return new TeamRepository($this->dic->database());
    }

    private function cmd(string $command): string
    {
        return $command;
    }

    private function link(string $command): string
    {
        return $this->ctrl->getLinkTarget($this->gui, $this->cmd($command));
    }

    private function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $this->cmd($command));
        exit;
    }

    private function form(string $command, array $inputs): StandardForm
    {
        return $this->ui->input()->container()->form()
            ->standard($this->ctrl->getFormAction($this->gui, $this->cmd($command)), $inputs);
    }

    /** Binds the request; returns the data or null if the input is invalid. */
    private function read(StandardForm &$form): ?array
    {
        $form = $form->withRequest($this->dic->http()->request());
        $data = $form->getData();
        return is_array($data) ? $data : null;
    }

    private function saved(string $command): never
    {
        $this->message('success', $this->lng('msg_obj_modified'), true);
        $this->redirect($command);
    }

    private function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
    }

    private function render(mixed $component): string
    {
        return $this->renderer->render($component);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    private function lng(string $key): string
    {
        return $this->dic->language()->txt($key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
