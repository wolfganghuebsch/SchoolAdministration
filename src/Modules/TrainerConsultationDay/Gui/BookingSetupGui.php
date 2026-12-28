<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Config\AccountAccess;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityAreaRepository;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Accounts\AccountScope;
use SchoolAdministration\Accounts\AccountService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AccountListRefresh;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoAccess;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\AutoCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingPool;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetup;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\BookingSetupService;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\DateMove;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\PoolDelete;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\RegistrationCodes;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\SlotObjectRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Booking\PoolColumns;
use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;
use SchoolAdministration\Recipients\Recipient;
use SchoolAdministration\Recipients\RecipientGrouper;
use SchoolAdministration\UI\AccountRefresh;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Consultation day > Set up booking, in steps (core UI Workflow, linear):
 * 1 settings (home category, start page after login), 2 group and booking
 * pool ("Create …" / "Update …" opens a confirmation screen with the
 * preview, never automatic, never twice), 3 letters (tab Serial letter).
 * The access of the trainers (pre-created accounts or registration codes,
 * one per letter) is created automatically (AutoAccess). The panel
 * "Access" lists the accounts of this entry (only for staff with edit
 * rights): message, reprint letter, delete.
 * Date, time window, appointment length and teams come from the sub tabs
 * Date and Teams.
 */
final class BookingSetupGui
{
    public const COMMANDS = ['bookingSetup', 'saveBookingSetup', 'previewBookingSetup', 'applyBookingSetup', 'accountAction', 'deleteAccounts', 'confirmDeletePool', 'deletePool', 'bookingAdvanced', 'saveBookingAdvanced', 'grantPathAccess', 'restoreBookingGroup', 'refreshAccounts', 'takeFoundAccounts'];
    private const NS_FOUND = 'xsa_tcd_acc_found';

    /** @var list<array{usr_id: int, entry_id: int, key: string, company: string}> result of "Refresh from the database" */
    private array $found = [];
    /** Commands of "Advanced › Access (fine settings)". */
    public const ADVANCED_COMMANDS = ['bookingAdvanced', 'saveBookingAdvanced', 'confirmDeletePool', 'deletePool'];
    /** Post variable of the home category picker (its async requests are forwarded). */
    public const CAT_POSTVAR = 'xsa_bks_cat';
    /** Administration default of the start page after login (plugin setting). */
    public const DEFAULT_LOGIN_SETTING = 'companies_login_target';

    private \ILIAS\DI\Container $dic;
    private \ILIAS\UI\Factory $ui;
    private \ilCtrlInterface $ctrl;
    private BookingSetupService $service;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->entryId = $gui->getEntry()->id;
        $db = $DIC->database();
        $this->service = new BookingSetupService(
            $DIC,
            $gui->getEntry(),
            (new DaySettingsRepository($db))->get($this->entryId),
            new BookingSetupRepository($db),
            new TeamRepository($db)
        );
    }

    public function execute(string $command): string
    {
        return match ($command) {
            'saveBookingSetup' => $this->save(false),
            'saveBookingAdvanced' => $this->save(true),
            'bookingAdvanced' => $this->showAdvanced(),
            'previewBookingSetup' => $this->preview($this->setup()),
            'applyBookingSetup' => $this->apply(),
            'accountAction' => $this->accountAction(),
            'deleteAccounts' => $this->deleteAccounts(),
            'confirmDeletePool' => $this->confirmDeletePool(),
            'deletePool' => $this->deletePool(),
            'grantPathAccess' => $this->grantPathAccess(),
            'restoreBookingGroup' => $this->restoreGroup(),
            'refreshAccounts' => $this->refreshAccounts(),
            'takeFoundAccounts' => $this->takeFoundAccounts(),
            default => $this->show(),
        };
    }

    private const DANGER_ANCHOR = 'xsa_bks_danger';

    /**
     * Step "3. Access" (user decision 2026-12-27, "viel zu viel text"): not
     * set up yet = one sentence, the kind of access and the button; set up =
     * one line of state and the next step. Everything else is collapsed
     * ("Show accounts", "Advanced"); a warning is only visible if there is
     * something to do. The fine settings (home category, start page after
     * login, bookings per company, deleting) are under "Settings › Access".
     */
    private function show(?\ilPropertyFormGUI $form = null): string
    {
        $setup = $this->setup();
        // codes for letters that came in since (e.g. corrections in "Resolve issues")
        AutoAccess::runQuietly($this->gui->getEntry());
        $status = new StepStatus($this->gui, $this->plugin);
        if (!$this->isSetUp($setup)) {
            $html = $this->locked() ? $status->box(3, 'bookingSetup') : '';
            return $html . $this->renderProblems($setup)
                . $this->render($this->ui->panel()->standard(
                    $this->txt('bks_plan_title_create'),
                    $this->ui->legacy('<p>' . $this->e($this->txt('bks_info')) . '</p>' . ($form ?? $this->form($setup, false))->getHTML())
                ))
                . $status->next(3);
        }
        $open = !$this->locked() && !$status->state(3)['done'];
        return $status->box(3, 'bookingSetup')
            . $this->renderProblems($setup)
            . ($open ? '<p>' . $this->render($this->updateButton($setup, true)) . '</p>' : '')
            . $this->renderPathAccess()
            . $this->renderAccessWarnings($setup)
            . ($open ? '' : '<p>' . $this->e($this->countLine($setup)) . '</p>')
            . $status->next(3)
            . $this->renderMore($setup, $form, !$open);
    }

    /** Group and booking list exist. */
    private function isSetUp(BookingSetup $setup): bool
    {
        return $this->service->groupExists($setup) && $this->service->poolExists($setup);
    }

    private function updateButton(BookingSetup $setup, bool $primary): \ILIAS\UI\Component\Button\Button
    {
        $link = $this->ctrl->getLinkTarget($this->gui, 'previewBookingSetup');
        $button = $primary
            ? $this->ui->button()->primary($this->txt('bks_update_button'), $link)
            : $this->ui->button()->standard($this->txt('bks_update_button'), $link);
        return $this->locked() || $this->service->problems($setup) !== [] ? $button->withUnavailableAction() : $button;
    }

    /** Collapsed: the accounts (or codes) and what is rarely needed. */
    private function renderMore(BookingSetup $setup, ?\ilPropertyFormGUI $form, bool $withUpdate): string
    {
        $access = $this->renderAccess($setup);
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_bks_more_' . $this->entryId);
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->setAllowMultiOpened(true);
        // sorting or paging the table loads the page again: it stays open
        $accordion->setUseSessionStorage(true);
        $accordion->addItem($this->e($this->txt($setup->usesAccounts() ? 'bks_show_accounts' : 'bks_show_codes')), $access, $this->found !== []);
        $accordion->addItem($this->e($this->txt('bks_more')), $this->renderState($setup, $withUpdate)
            . ($form ?? $this->form($setup, false))->getHTML()
            . ($this->locked() ? '' : AccountRefresh::button($this->plugin, $this->ctrl->getFormAction($this->gui, 'refreshAccounts'), 'refreshAccounts')), $form !== null);
        return $accordion->getHTML();
    }

    /**
     * Warning if the companies may not read a category above the object
     * (then ILIAS does not open the booking view after login), with the
     * button "Grant read access" if the user may change the permissions.
     */
    private function renderPathAccess(): string
    {
        $missing = $this->service->missingPathAccess();
        if ($missing === []) {
            return '';
        }
        // the repository root has no own title: core name "Magazin" / "Repository"
        $titles = array_map(fn(int $refId) => '„' . (\ilObject::_lookupType($refId, true) === 'root'
            ? $this->dic->language()->txt('repository')
            : \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId))) . '“', $missing);
        $allowed = array_filter($missing, fn(int $refId) => $this->dic->access()->checkAccess('edit_permission', '', $refId));
        $box = $this->ui->messageBox()->failure($this->e(
            sprintf($this->txt('bks_path_missing'), implode(', ', $titles))
            . ' ' . $this->txt(count($allowed) === count($missing) ? 'bks_path_fix' : 'bks_path_ask_admin')
        ));
        if ($allowed !== []) {
            $box = $box->withButtons([$this->ui->button()->standard(
                $this->txt('bks_path_grant'),
                $this->ctrl->getLinkTarget($this->gui, 'grantPathAccess')
            )]);
        }
        return $this->render($box);
    }

    /** "Restore group": core restore from the trash (group with pool), then the accounts as members. */
    private function restoreGroup(): string
    {
        try {
            $this->service->restoreGroup($this->setup());
            $this->message('success', $this->txt('bks_group_restored'), true);
        } catch (\Throwable $e) {
            $this->message('failure', $this->e($this->txt('bks_group_restore_failed') . ' ' . $e->getMessage()), true);
        }
        $this->ctrl->redirect($this->gui, 'bookingSetup');
        return '';
    }

    private function grantPathAccess(): string
    {
        $left = $this->service->grantPathAccess();
        $this->message($left === [] ? 'success' : 'failure', $this->txt($left === [] ? 'bks_path_granted' : 'bks_path_ask_admin'), true);
        $this->ctrl->redirect($this->gui, 'bookingSetup');
        return '';
    }

    /** "Advanced › Access (fine settings)": rarely needed settings and deleting. */
    private function showAdvanced(?\ilPropertyFormGUI $form = null): string
    {
        $setup = $this->setup();
        return (new StepStatus($this->gui, $this->plugin))->lockBox() . Intro::html($this->plugin, 'bks_advanced_info')
            . $this->render($this->ui->panel()->standard(
                $this->txt('bks_advanced'),
                $this->ui->legacy(($form ?? $this->form($setup, true))->getHTML())
            ))
            . $this->renderObjects($setup)
            . ($this->locked() ? '' : $this->renderDangerZone($setup));
    }

    /** Links to the core group and pool for staff, each opening in a new tab. */
    private function renderObjects(BookingSetup $setup): string
    {
        $links = [];
        if ($this->service->groupExists($setup)) {
            $links[] = [\ilLink::_getStaticLink($setup->grpRefId, 'grp'), 'bks_open_group'];
        }
        if ($this->service->poolExists($setup)) {
            $links[] = [$this->poolLink($setup), 'bks_open_pool'];
        }
        if ($links === []) {
            return '';
        }
        $html = '';
        foreach ($links as [$url, $label]) {
            $html .= '<p>' . $this->render($this->ui->link()->standard($this->txt($label), $url)->withOpenInNewViewport(true)) . '</p>';
        }
        return $this->render($this->ui->panel()->standard($this->txt('bks_objects'), $this->ui->legacy($html)));
    }

    /** One line why another start page would win after login, '' if none. */
    private function startPageIssue(BookingSetup $setup, bool $beforeApply): string
    {
        $issue = $this->service->startPageIssue($setup, $beforeApply);
        return $issue === null ? '' : vsprintf($this->txt($issue[0]), $issue[1]);
    }

    /** The stored setup with the defaults of the administration. */
    private function setup(): BookingSetup
    {
        $setup = $this->service->setup();
        if ($setup->catRefId <= 0) {
            $setup->catRefId = (new EntityAreaRepository($this->dic->database()))->getHomeArea(Audience::entity(Audience::ofEntry($this->dic->database(), $this->entryId))) ?? 0;
        }
        if (!in_array($setup->loginTarget, BookingSetup::LOGIN_TARGETS, true)) {
            $default = (new Settings())->get(self::DEFAULT_LOGIN_SETTING, BookingSetup::LOGIN_VIEW);
            $setup->loginTarget = in_array($default, BookingSetup::LOGIN_TARGETS, true) ? $default : BookingSetup::LOGIN_VIEW;
        }
        return $setup;
    }

    /** Collapsed under "Advanced": group, booking list and times, "Update …" (unless it is already on top). */
    private function renderState(BookingSetup $setup, bool $withUpdate): string
    {
        $entry = $this->gui->getEntry();
        $day = (new DaySettingsRepository($this->dic->database()))->get($this->entryId);
        $teams = (new TeamRepository($this->dic->database()))->getByEntry($this->entryId);
        $list = $this->ui->listing()->property()
            ->withProperty($this->txt('bks_day'), sprintf(
                $this->txt('bks_day_value'),
                $entry->eventDate !== null ? date('d.m.Y', (int) strtotime($entry->eventDate)) : $this->txt('bks_no_date'),
                $day->start,
                $day->end,
                $day->slotMinutes,
                $day->getSlotCount()
            ))
            ->withProperty($this->txt('tcd_set_teams'), (string) count($teams))
            ->withProperty($this->txt('bks_group'), (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($setup->grpRefId)))
            ->withProperty($this->txt('bks_pool'), (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($setup->poolRefId)))
            ->withProperty($this->txt('bks_columns'), $this->txt(
                (new PoolColumns($this->plugin))->exists((int) \ilObject::_lookupObjId($setup->poolRefId)) ? 'bks_columns_on_short' : 'bks_columns_off_short'
            ))
            ->withProperty($this->txt('bks_delete_label'), $this->ui->link()->standard(
                $this->txt('bks_delete_see_danger'),
                $this->ctrl->getLinkTarget($this->gui, 'bookingAdvanced', self::DANGER_ANCHOR)
            ));
        return '<p>' . $this->e($this->txt('bks_state_info_created')) . '</p>'
            . ($withUpdate ? '<p>' . $this->render($this->updateButton($setup, false)) . '</p>' : '')
            . $this->render($list);
    }

    /** Boxes for what must be fixed first: group in the trash or deleted, no date, no team … */
    private function renderProblems(BookingSetup $setup): string
    {
        $boxes = [];
        // group in the trash: one warning with "Restore"; deleted for good: say so
        $groupState = $this->service->groupState($setup);
        if ($groupState === BookingSetupService::GROUP_TRASH) {
            $boxes[] = $this->ui->messageBox()->failure($this->e($this->txt('bks_group_in_trash')))
                ->withButtons([$this->ui->button()->standard(
                    $this->txt('bks_group_restore'),
                    $this->ctrl->getLinkTarget($this->gui, 'restoreBookingGroup')
                )]);
        } elseif ($groupState === BookingSetupService::GROUP_DELETED) {
            $boxes[] = $this->ui->messageBox()->info($this->e($this->txt('bks_group_deleted')));
        }
        $problems = array_values(array_diff($this->service->problems($setup), ['bks_group_in_trash']));
        if ($problems !== []) {
            $boxes[] = $this->problemsBox($problems);
        }
        return $boxes === [] ? '' : $this->render($boxes);
    }

    /**
     * Why the main button is disabled, with links to where it is fixed.
     *
     * @param list<string> $problems lang keys
     */
    private function problemsBox(array $problems): \ILIAS\UI\Component\MessageBox\MessageBox
    {
        $targets = [
            'bks_need_date' => ['bks_to_date', $this->ctrl->getLinkTarget($this->gui, 'settings')],
            'bks_need_slots' => ['bks_to_date', $this->ctrl->getLinkTarget($this->gui, 'settings')],
            'bks_need_teams' => ['bks_to_teams', $this->ctrl->getLinkTarget($this->gui, 'settings')],
            'bks_need_category' => ['bks_to_settings', $this->ctrl->getLinkTarget($this->gui, 'bookingAdvanced')],
            'bks_no_create' => ['bks_to_settings', $this->ctrl->getLinkTarget($this->gui, 'bookingAdvanced')],
        ];
        $links = [];
        foreach ($problems as $key) {
            if (isset($targets[$key])) {
                [$label, $url] = $targets[$key];
                $links[$label] = $this->ui->link()->standard($this->txt($label), $url);
            }
        }
        return $this->ui->messageBox()->info(
            $this->e($this->txt('bks_blocked') . ' ' . implode(' ', array_map(fn(string $k) => $this->txt($k), $problems)))
        )->withLinks(array_values($links));
    }

    /**
     * Legacy property form because only it has the repository tree picker
     * (like the class groups). Step "3. Access": the kind of access only;
     * $advanced: home category, start page after login, bookings per company.
     */
    private function form(BookingSetup $setup, bool $advanced): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, $advanced ? 'saveBookingAdvanced' : 'saveBookingSetup'));
        // step 3: the radio group explains itself (no second text saying the same)
        if ($advanced) {
            $form->setDescription($this->txt('bks_advanced_form_info'));
        }
        $form->setShowTopButtons(false);

        if (!$advanced) {
            $access = new \ilRadioGroupInputGUI($this->txt('acc_mode'), 'access_mode');
            // the two options explain themselves; what a change does only matters once set up
            $created = $this->isSetUp($setup);
            if ($created) {
                $access->setInfo($this->txt('acc_mode_info'));
            }
            foreach (BookingSetup::ACCESS_MODES as $mode) {
                $option = new \ilRadioOption($this->txt('acc_mode_' . $mode), $mode);
                $option->setInfo($this->txt('acc_mode_' . $mode . '_info'));
                $access->addOption($option);
            }
            $access->setValue($setup->accessMode);
            $access->setDisabled($this->locked());
            $form->addItem($access);
            if (!$this->locked()) {
                // not set up yet: one button that keeps the choice and shows what will be created
                $form->addCommandButton('saveBookingSetup', !$created && $this->service->problems($setup) === []
                    ? $this->txt('bks_create_button') : $this->dic->language()->txt('save'));
            }
            return $form;
        }

        if ($this->service->groupExists($setup)) {
            $cat = new \ilNonEditableValueGUI($this->txt('bks_category'), 'cat_info');
            $cat->setValue((string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($setup->catRefId)));
            $cat->setInfo($this->txt('bks_category_fixed'));
            $form->addItem($cat);
        } else {
            $cat = new \ilRepositorySelector2InputGUI($this->txt('bks_category'), self::CAT_POSTVAR, false, $form);
            $cat->setInfo($this->txt('bks_category_info'));
            $cat->setRequired(true);
            $explorer = $cat->getExplorerGUI();
            $explorer->setRootId(ROOT_FOLDER_ID);
            $explorer->setTypeWhiteList(['root', 'cat']);
            $explorer->setSelectableTypes(['cat']);
            if ($setup->catRefId > 0) {
                $explorer->setPathOpen($setup->catRefId);
                $cat->setValue($setup->catRefId);
            }
            $form->addItem($cat);
        }

        $login = new \ilRadioGroupInputGUI($this->txt('bks_login'), 'login_target');
        $login->setInfo($this->txt('bks_login_info'));
        foreach (BookingSetup::LOGIN_TARGETS as $target) {
            $login->addOption(new \ilRadioOption($this->txt('bks_login_' . $target), $target));
        }
        $login->setValue($setup->loginTarget);
        // one line if another start page would win (only once set up)
        if ($this->service->groupExists($setup) && ($issue = $this->startPageIssue($setup, false)) !== '') {
            $login->setAlert($issue);
        }
        $form->addItem($login);

        $max = new \ilNumberInputGUI($this->txt('bks_max_bookings'), 'max_bookings');
        $max->setInfo($this->txt('bks_max_bookings_info'));
        $max->setMinValue(1);
        $max->setMaxValue(99);
        $max->setDecimals(0);
        $max->setSize(3);
        $max->setRequired(true);
        $max->setValue((string) $setup->maxBookings);
        $form->addItem($max);

        if ($this->locked()) {
            array_map(static fn($item) => $item instanceof \ilNonEditableValueGUI ? null : $item->setDisabled(true), $form->getItems());
        } else {
            $form->addCommandButton('saveBookingAdvanced', $this->dic->language()->txt('save'));
        }
        return $form;
    }

    /** Public: the entry GUI forwards the async requests of the category picker. */
    public function buildForm(): \ilPropertyFormGUI
    {
        return $this->form($this->setup(), true);
    }

    private function save(bool $advanced): string
    {
        $setup = $this->setup();
        $form = $this->form($setup, $advanced);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $advanced ? $this->showAdvanced($form) : $this->show($form);
        }
        if ($advanced) {
            if (!$this->service->groupExists($setup)) {
                $setup->catRefId = (int) $form->getInput(self::CAT_POSTVAR);
            }
            $target = (string) $form->getInput('login_target');
            $setup->loginTarget = in_array($target, BookingSetup::LOGIN_TARGETS, true) ? $target : BookingSetup::LOGIN_VIEW;
            $setup->maxBookings = max(1, min(99, (int) $form->getInput('max_bookings')));
        } else {
            $mode = (string) $form->getInput('access_mode');
            $setup->accessMode = in_array($mode, BookingSetup::ACCESS_MODES, true) ? $mode : BookingSetup::ACCESS_ACCOUNTS;
        }
        (new BookingSetupRepository($this->dic->database()))->save($setup);
        // the start page takes effect at once, not only with "Update"
        if ($advanced && $this->service->groupExists($setup)) {
            $this->service->applyLoginTarget($setup);
        }
        // after a mode change the letters get the access of the new mode
        AutoAccess::runQuietly($this->gui->getEntry());
        if (!$advanced && !$this->isSetUp($setup) && $this->service->problems($setup) === []) {
            $this->ctrl->redirect($this->gui, 'previewBookingSetup');
        }
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->ctrl->redirect($this->gui, $advanced ? 'bookingAdvanced' : 'bookingSetup');
        return '';
    }

    /**
     * Confirmation screen: only the button creates. Visible is what a
     * teacher has to know (accounts, appointments, bookings per account) and
     * what she has to do afterwards; the ILIAS objects are collapsed under
     * "Technical details" (user decision 2026-12-27).
     */
    private function preview(BookingSetup $setup): string
    {
        $problems = $this->service->problems($setup);
        if ($problems !== []) {
            $this->message('failure', $this->e(implode(' ', array_map(fn(string $k) => $this->txt($k), $problems))), true);
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        $new = !$this->isSetUp($setup);
        $plan = $this->service->plan($setup);
        $slots = $plan['slots'];
        $outdated = $setup->usesAccounts() ? AutoAccess::countOutdated($this->entryId) : 0;
        $hasRole = (new AutoCodes($this->dic->database()))->role($this->entryId) !== null;
        $renames = $this->renames($setup);

        $numbers = [];
        if ($hasRole) {
            $numbers[$setup->usesAccounts() ? 'bks_plan_n_accounts' : 'bks_plan_n_codes'] = (new AutoAccess($this->dic->database(), $this->plugin))->countMissing($this->gui->getEntry());
        }
        $numbers['bks_plan_n_renew'] = $outdated;
        $numbers[$new ? 'bks_plan_n_slots' : 'bks_plan_n_slots_new'] = count($slots['create']);
        $numbers['bks_plan_n_removed'] = count($slots['remove']);
        $numbers['bks_plan_n_booked'] = count($slots['keep']) + count($slots['orphans']);
        $list = $this->ui->listing()->property();
        foreach (array_filter($numbers) as $key => $number) {
            $list = $list->withProperty($this->txt($key), (string) $number);
        }
        if ($new) {
            $list = $list->withProperty($this->txt('bks_plan_n_limit'), sprintf($this->txt('bks_plan_at_most'), $setup->maxBookings));
        }

        $texts = '<p>' . $this->e($this->txt($new ? 'bks_plan_create_info' : 'bks_plan_update_info')) . '</p>';
        if (!$new && array_filter($numbers) === [] && $renames === []) {
            $texts = '<p>' . $this->e($this->txt('bks_plan_nothing_new')) . '</p>';
        }

        // only what somebody has to do
        $todo = [];
        if (!$hasRole) {
            $todo[] = $this->txt('bks_codes_no_role');
        }
        if ($renames !== [] || $outdated > 0) {
            $todo[] = $this->txt('bks_plan_print_again');
        }
        foreach ($slots['orphans'] as $object) {
            $todo[] = sprintf($this->txt('bks_plan_slots_orphan'), \ilBookingObject::lookupTitle($object->objectId));
        }

        $toolbar = new \ilToolbarGUI();
        $toolbar->setFormAction($this->ctrl->getFormAction($this->gui, 'applyBookingSetup'));
        $toolbar->addFormButton($this->txt($new ? 'bks_create' : 'bks_update'), 'applyBookingSetup', null, true);
        $toolbar->addFormButton($this->dic->language()->txt('cancel'), 'bookingSetup');

        $content = [
            $this->ui->legacy($texts),
            $list,
        ];
        if ($todo !== []) {
            $content[] = $this->ui->messageBox()->info(implode('<br>', array_map([$this, 'e'], $todo)));
        }
        $content[] = $this->ui->legacy($toolbar->getHTML());
        return Intro::compose(
            $this->plugin,
            $this->render($this->ui->panel()->standard($this->txt($new ? 'bks_plan_title_create' : 'bks_plan_title_update'), $content)),
            $this->render($this->ui->listing()->unordered(array_map([$this, 'e'], $this->technicalDetails($setup, $plan, $renames)))),
            'bks_plan',
            'bks_plan_details'
        );
    }

    /** @return list<array{usr_id: int, old: string, new: string}> never used accounts whose login follows an older scheme */
    private function renames(BookingSetup $setup): array
    {
        if (!$setup->usesAccounts()) {
            return [];
        }
        $parents = Audience::isParents(Audience::ofEntry($this->dic->database(), $this->entryId));
        return (new AccountService($this->dic->database()))->renamePlan($this->entryId, AccountAccess::loginPrefix($parents), $parents);
    }

    /**
     * What happens in ILIAS, for the administration.
     *
     * @param list<array{usr_id: int, old: string, new: string}> $renames
     * @return list<string>
     */
    private function technicalDetails(BookingSetup $setup, array $plan, array $renames): array
    {
        $text = new TeamText($this->plugin);
        $slots = $plan['slots'];
        $items = [
            $plan['group'] === BookingSetupService::CREATE
                ? sprintf($this->txt('bks_plan_group_create'), $this->groupTitle($this->gui->getEntry()->eventDate), (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($setup->catRefId)))
                : $this->txt('bks_plan_group_keep'),
            $this->txt($plan['pool'] === BookingSetupService::CREATE ? 'bks_plan_pool_create' : 'bks_plan_pool_keep'),
            sprintf($this->txt('bks_plan_limit'), $setup->maxBookings),
        ];
        foreach (['create', 'update', 'keep', 'remove'] as $kind) {
            if ($slots[$kind] !== []) {
                $items[] = sprintf($this->txt('bks_plan_slots_' . $kind), count($slots[$kind]));
            }
        }
        if ($this->service->offlineObjects($setup) > 0) {
            $items[] = $this->txt('bks_plan_online');
        }
        // trainers book only in the booking view of the plugin
        $items[] = $this->txt($this->service->bookingLinkRefId($setup) > 0 ? 'bks_plan_link_keep' : 'bks_plan_link_create');
        $items[] = $this->txt('bks_plan_pool_hidden');
        if ($renames !== []) {
            $items[] = sprintf(
                $this->txt('acc_plan_rename'),
                count($renames),
                implode(', ', array_map(static fn(array $r) => $r['old'] . ' → ' . $r['new'], $renames))
            );
        }
        $items[] = sprintf($this->txt('bks_plan_admins'), $plan['admins'] === [] ? '–' : implode(', ', array_map(fn(int $id) => $text->name($id), $plan['admins'])));
        $items[] = sprintf($this->txt('bks_plan_login'), $this->txt('bks_login_' . $setup->loginTarget));
        $issue = $this->startPageIssue($setup, true);
        if ($issue !== '') {
            $items[] = $issue;
        }
        return $items;
    }

    private function apply(): string
    {
        $setup = $this->setup();
        $first = !$this->isSetUp($setup);
        try {
            $slots = count($this->service->plan($setup)['slots']['create']);
            $result = $this->service->apply(
                $setup,
                $this->groupTitle($this->gui->getEntry()->eventDate),
                $this->gui->getEntry()->title,
                $this->slotTexts(),
                new PoolColumns($this->plugin)
            );
        } catch (\Throwable $e) {
            $this->message('failure', $this->e($this->txt('bks_failed') . ' ' . $e->getMessage()), true);
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        // never used accounts get a login name of the current scheme (letters must be printed again)
        $renamed = 0;
        if ($setup->usesAccounts()) {
            $renamed = (new AccountService($this->dic->database()))->rename($this->entryId, $this->renames($setup));
        }
        // the button creates the accounts (or codes) of all letters without one
        try {
            $access = new AutoAccess($this->dic->database(), $this->plugin);
            // after new data: never used accounts are deleted and created again; registered ones stay
            $access->renewOutdated($this->gui->getEntry());
            $codes = $access->run($this->gui->getEntry());
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa create access: ' . $e->getMessage());
            $codes = 0;
        }
        // only numbers a teacher knows: accounts and appointments, not the ILIAS objects
        $done = $first || $codes + $slots > 0
            ? sprintf($this->txt(($first ? 'bks_done_created_' : 'bks_done_updated_') . $setup->accessMode), $codes, $slots)
            : $this->txt('bks_done_updated');
        $this->message('success', $done
            . ($result['columns'] ? '' : ' ' . $this->txt('bks_columns_failed'))
            . ($renamed > 0 ? ' ' . sprintf($this->txt('acc_renamed'), $renamed) : ''), true);
        $this->ctrl->redirect($this->gui, 'bookingSetup');
    }

    /** @return callable(Team): array{team: string, room: string, teachers: string} texts of the appointments of a team */
    private function slotTexts(): callable
    {
        $text = new TeamText($this->plugin);
        $numbers = [];
        foreach ((new TeamRepository($this->dic->database()))->getByEntry($this->entryId) as $i => $team) {
            $numbers[$team->id] = $i + 1;
        }
        return fn(Team $team): array => [
            'team' => $text->shortLabel($team, $numbers[$team->id] ?? 1),
            'room' => trim($team->room),
            // description: room and the teachers once, "Raum 102 · Frau A, Herr B"
            'teachers' => implode(' · ', array_filter([
                trim($team->room) !== '' ? sprintf($this->txt('bks_desc_room'), trim($team->room)) : '',
                implode(', ', $text->teachers($team)),
            ], 'strlen')),
        ];
    }

    /** A new room on a locked day: also in the texts of the booking list. */
    public function rewriteSlotTexts(): void
    {
        $this->service->rewriteTexts($this->service->setup(), $this->slotTexts(), new PoolColumns($this->plugin));
    }

    /** The day moved: group and pool named after the date, and the end of the access, follow. */
    public function moveDate(?string $oldDate): void
    {
        $this->service->renameObjects($this->service->setup(), $this->groupTitle($oldDate), $this->groupTitle($this->gui->getEntry()->eventDate));
        (new DateMove($this->dic->database()))->run($this->entryId, $oldDate, $this->gui->getEntry()->eventDate);
    }

    private function locked(): bool
    {
        return \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($this->entryId);
    }

    private function groupTitle(?string $date): string
    {
        return sprintf($this->txt('bks_group_title'), $date !== null ? date('d.m.Y', (int) strtotime($date)) : '');
    }

    // ---------------------------------------------------------------------
    // Registration codes
    // ---------------------------------------------------------------------

    /** @return array<string, Recipient> one recipient per letter, as in the letters */
    private function recipients(): array
    {
        $sources = new SourceRepository($this->dic->database());
        return (new RecipientGrouper())->group(
            $sources->getTrainees($this->entryId),
            $sources->getPlaceholderMapping($this->entryId)->groupColumn()
        );
    }

    /** "Access is set up: 29 of 29 invitations have an account." */
    private function countLine(BookingSetup $setup): string
    {
        $accounts = $setup->usesAccounts();
        $db = $this->dic->database();
        $recipients = $this->recipients();
        $stored = array_flip(array_map(
            [CodeSync::class, 'storedKey'],
            array_map('strval', array_keys($accounts
                ? (new AccountRepository($db))->accountsByKey($this->entryId)
                : (new RegistrationCodes($db))->getAll($this->entryId)))
        ));
        $with = count(array_filter(array_keys($recipients), static fn($k) => isset($stored[CodeSync::storedKey((string) $k)])));
        return sprintf($this->txt($accounts ? 'acc_count' : 'bks_codes_count'), $with, count($recipients));
    }

    /** Visible only if something is missing that somebody has to set. */
    private function renderAccessWarnings(BookingSetup $setup): string
    {
        $html = '';
        if (!$setup->usesAccounts() && !PublicLinks::registrationWithCodes()) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('bks_codes_reg_off')));
        }
        if ((new AutoCodes($this->dic->database()))->role($this->entryId) === null) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('bks_codes_no_role')));
        }
        return $html;
    }

    /** Collapsed: validity, tables of accounts (and codes in code mode). Read-only besides the row actions. */
    private function renderAccess(BookingSetup $setup): string
    {
        $accounts = $setup->usesAccounts();
        $recipients = $this->recipients();
        $html = '<p>' . $this->e($this->txt($accounts ? 'acc_info' : 'bks_codes_info')) . '</p>'
            . ($accounts ? '' : Intro::more($this->plugin, 'bks_codes_info'));
        $until = AccountAccess::accessUntil($this->gui->getEntry()->eventDate);
        if ($until !== null) {
            $html .= '<p>' . $this->e(sprintf($this->txt('bks_codes_until'), date('d.m.Y', (int) strtotime($until)))) . '</p>';
        }
        $html .= AccountRefresh::foundTable($this->plugin, $this->found, $this->ctrl->getLinkTarget($this->gui, 'takeFoundAccounts'), self::NS_FOUND)
            . $this->renderAccountTable($setup, $recipients);
        return $accounts ? $html : $html . $this->renderCodeTable($recipients);
    }

    /**
     * Accounts of THIS entry only (pre-created and taken over from codes):
     * whether a letter had an effect, contact single companies.
     *
     * @param array<string, Recipient> $recipients
     */
    private function renderAccountTable(BookingSetup $setup, array $recipients): string
    {
        $rows = (new AccountRepository($this->dic->database()))->byEntry($this->entryId);
        if ($rows === []) {
            return '';
        }
        $inData = array_flip(array_map(static fn($k) => CodeSync::storedKey((string) $k), array_keys($recipients)));
        $bookings = AccountService::bookingCounts($setup->poolRefId);
        $records = [];
        foreach ($rows as $usrId => $row) {
            $info = AccountService::info($usrId);
            if (!$info['exists']) {
                continue;
            }
            $company = $row['label'];
            if ($row['origin'] === AccountRepository::ORIGIN_ACCOUNT && !isset($inData[(string) $row['recipient_key']])) {
                $company .= ' (' . $this->txt('bks_codes_not_in_data') . ')';
            }
            $last = $info['last_login'] !== '' ? date('d.m.Y H:i', (int) strtotime($info['last_login'])) : $this->txt('acc_never');
            $records[] = [
                'id' => (string) $usrId,
                'data' => [
                    'company' => ListTable::text($company),
                    'login' => ListTable::text($info['login']),
                    'name' => ListTable::text(trim($info['firstname'] . ' ' . $info['lastname'])),
                    'email' => ListTable::text($info['email']),
                    'last' => ListTable::text($last),
                    'bookings' => $bookings[$usrId] ?? 0,
                ],
                'sort' => ['company' => $company, 'last' => $info['last_login'], 'login' => $info['login']],
                'disabled' => $this->locked() ? ['reprint', 'delete'] : ($row['origin'] === AccountRepository::ORIGIN_ACCOUNT ? [] : ['reprint']),
            ];
        }
        $column = $this->ui->table()->column();
        $link = $this->ctrl->getLinkTarget($this->gui, 'accountAction');
        $table = (new ListTable('xsa_tcd_accounts', $this->txt('acc_table'), [
            'company' => $column->text($this->txt('acc_company')),
            'login' => $column->text($this->txt('acc_login')),
            'name' => $column->text($this->txt('acc_name')),
            'email' => $column->text($this->txt('acc_email')),
            'last' => $column->text($this->txt('acc_last_login')),
            'bookings' => $column->number($this->txt('acc_bookings')),
        ], $records, 100))
            ->withRowAction('mail', $this->txt('acc_mail'), $link, LettersGui::NS_ACCOUNTS)
            ->withStandardAction('reprint', $this->txt('acc_reprint'), $link, LettersGui::NS_ACCOUNTS)
            ->withStandardAction('delete', $this->txt('acc_delete'), $link, LettersGui::NS_ACCOUNTS);
        return '<p>' . $this->e($this->txt('acc_table_info')) . '</p>' . $table->render();
    }

    /** @param array<string, Recipient> $recipients */
    private function renderCodeTable(array $recipients): string
    {
        $codes = (new RegistrationCodes($this->dic->database()))->getAll($this->entryId);
        if ($codes === []) {
            return '';
        }
        $records = [];
        foreach ($codes as $key => $c) {
            $inData = isset($recipients[$key]);
            $records[] = [
                'id' => (string) $c['code_id'],
                'data' => [
                    'code' => ListTable::text($c['code']),
                    'recipient' => ListTable::text($inData ? $recipients[$key]->getDisplayName() : $c['label'] . ' (' . $this->txt('bks_codes_not_in_data') . ')'),
                    'used' => $c['used'],
                ],
                'sort' => ['code' => $c['code'], 'recipient' => $c['label'], 'used' => (int) $c['used']],
            ];
        }
        $column = $this->ui->table()->column();
        return (new ListTable('xsa_tcd_codes', $this->txt('bks_codes'), [
            'recipient' => $column->text($this->txt('bks_codes_recipient')),
            'code' => $column->text($this->txt('bks_codes_code')),
            'used' => $column->boolean($this->txt('bks_codes_used'), $this->dic->language()->txt('yes'), $this->dic->language()->txt('no')),
        ], $records, 100))->render();
    }

    /** Row actions of the account table: message (core mail), reprint letters, delete (confirmation). */
    private function accountAction(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $name = LettersGui::NS_ACCOUNTS . \ILIAS\UI\URLBuilder::SEPARATOR . ListTable::ACTION;
        $action = $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : '';
        $ids = AccountScope::filter(
            ListTable::getRequestedIds(LettersGui::NS_ACCOUNTS),
            (new AccountRepository($this->dic->database()))->byEntry($this->entryId),
            $this->entryId
        );
        if ($action !== 'mail' && \SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock::lockedQuietly($this->entryId)) {
            $this->message('failure', $this->txt('lock_blocked'), true);
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        if ($ids === []) {
            $this->message('failure', $this->txt('acc_none_selected'), true);
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        if ($action === 'mail') {
            $this->ctrl->redirectToURL(\ilMailFormCall::getRedirectTarget(
                $this->gui,
                'bookingSetup',
                [],
                ['type' => 'new', 'rcp_to' => implode(',', array_map(static fn(int $id) => \ilObjUser::_lookupLogin($id), $ids))]
            ));
        }
        if ($action === 'reprint') {
            // LettersGui reads the same ids and prints only these letters
            $this->ctrl->redirectToURL($this->ctrl->getLinkTarget($this->gui, 'reprintLetters', '', false, false)
                . '&' . http_build_query([LettersGui::NS_ACCOUNTS . \ILIAS\UI\URLBuilder::SEPARATOR . ListTable::IDS => $ids]));
        }
        // delete: confirmation like core
        // one row of buttons, with "notify by e-mail" (only for this delete)
        $items = [];
        foreach ($ids as $usrId) {
            $info = AccountService::info($usrId);
            $items[] = ['name' => 'usr_ids[]', 'value' => (string) $usrId, 'label' => $info['login'] . ' – ' . trim($info['firstname'] . ' ' . $info['lastname'])];
        }
        return \SchoolAdministration\UI\DeleteForm::build(
            $this->plugin,
            $this->ctrl->getFormAction($this->gui, 'deleteAccounts'),
            'deleteAccounts',
            'bookingSetup',
            $this->txt('acc_delete_confirm'),
            $items,
            true
        )->getHTML();
    }

    /** "Refresh from the database" (POST), only the accounts of this entry. */
    private function refreshAccounts(): string
    {
        if ($this->dic->http()->request()->getMethod() !== 'POST') {
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        $result = (new AccountListRefresh($this->dic->database()))->run($this->entryId);
        $this->found = $result['found'];
        $this->message('success', AccountRefresh::message($this->plugin, $result));
        return $this->show();
    }

    /** "Take over" in the table of found accounts (only suggestions of this entry). */
    private function takeFoundAccounts(): string
    {
        $ids = array_map('intval', ListTable::getRequestedIds(self::NS_FOUND));
        $count = (new AccountListRefresh($this->dic->database()))->takeOver($ids, $this->entryId);
        $this->message('success', sprintf($this->txt('acc_found_taken'), $count), true);
        $this->ctrl->redirect($this->gui, 'bookingSetup');
        return '';
    }

    private function deleteAccounts(): string
    {
        $post = $this->dic->http()->wrapper()->post();
        $ids = $post->has('usr_ids')
            ? $post->retrieve('usr_ids', $this->dic->refinery()->kindlyTo()->listOf($this->dic->refinery()->kindlyTo()->int()))
            : [];
        // only accounts of this entry, never other users
        $notify = \SchoolAdministration\UI\DeleteForm::notifyRequested();
        $count = (new AccountService($this->dic->database()))->delete($ids, $this->entryId, $notify);
        $this->message('success', sprintf($this->txt($notify ? 'acc_deleted' : 'acc_deleted_no_mail'), $count), true);
        $this->ctrl->redirect($this->gui, 'bookingSetup');
        return '';
    }

    // ---------------------------------------------------------------------
    // Delete booking pool
    // ---------------------------------------------------------------------

    /** Confirmation: what happens, booked appointments with companies, option to inform them. */
    private function confirmDeletePool(): string
    {
        $setup = $this->setup();
        if (!$this->service->poolExists($setup)) {
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        return $this->renderDeleteForm($this->deleteForm($setup), $setup);
    }

    private function renderDeleteForm(\ilPropertyFormGUI $form, BookingSetup $setup): string
    {
        $count = count(BookingPool::get($setup->poolRefId)?->getReservations() ?? []);
        $html = $count > 0 ? $this->render($this->ui->messageBox()->failure($this->txt('bks_delete_warning'))) : '';
        return $html . $form->getHTML();
    }

    private function deleteForm(BookingSetup $setup): \ilPropertyFormGUI
    {
        $byUser = PoolDelete::byUser(BookingPool::get($setup->poolRefId)?->getReservations() ?? []);
        $count = array_sum(array_map('count', $byUser));
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'deletePool'));
        $form->setTitle($this->txt('bks_delete_title'));
        $form->setDescription($this->txt('bks_delete_info'));
        $info = new \ilNonEditableValueGUI($this->txt('bks_delete_bookings'), 'bookings', true);
        $lines = [];
        foreach ($byUser as $userId => $appointments) {
            $lines[] = $this->e(\ilObjUser::_lookupFullname($userId)) . ': ' . $this->e(implode(', ', array_map(
                static fn(array $a) => $a['object'],
                $appointments
            )));
        }
        $info->setValue($count === 0 ? $this->e($this->txt('bks_delete_no_bookings')) : sprintf($this->e($this->txt('bks_delete_count')), $count) . '<br>' . implode('<br>', $lines));
        $form->addItem($info);
        if ($count > 0) {
            $notify = new \ilCheckboxInputGUI($this->txt('bks_delete_notify'), 'notify');
            $notify->setInfo($this->txt('bks_delete_notify_info'));
            $notify->setChecked(true);
            $form->addItem($notify);
        }
        // must be ticked; checked again on the server in deletePool()
        $confirm = new \ilCheckboxInputGUI($this->txt('bks_delete_confirm'), 'confirm_delete');
        $confirm->setInfo($this->txt('bks_delete_confirm_info'));
        $confirm->setRequired(true);
        $form->addItem($confirm);
        $form->addCommandButton('deletePool', $this->txt('bks_delete_do'));
        $form->addCommandButton('bookingAdvanced', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function deletePool(): string
    {
        $setup = $this->setup();
        if (!$this->service->poolExists($setup)) {
            $this->ctrl->redirect($this->gui, 'bookingSetup');
        }
        $post = $this->dic->http()->wrapper()->post();
        $confirmed = $post->has('confirm_delete') && $post->retrieve('confirm_delete', $this->dic->refinery()->kindlyTo()->bool());
        if (!$confirmed) {
            $form = $this->deleteForm($setup);
            $form->setValuesByPost();
            $form->getItemByPostVar('confirm_delete')->setAlert($this->txt('bks_delete_confirm_missing'));
            $this->message('failure', $this->txt('bks_delete_confirm_missing'));
            return $this->renderDeleteForm($form, $setup);
        }
        $notify = $post->has('notify') && $post->retrieve('notify', $this->dic->refinery()->kindlyTo()->bool());
        $byUser = PoolDelete::byUser(BookingPool::get($setup->poolRefId)?->getReservations() ?? []);
        $poolRefId = $setup->poolRefId;
        // forget the pool first: group, accounts, codes and letters stay
        $db = $this->dic->database();
        $teams = new TeamRepository($db);
        foreach (PoolDelete::forget($setup, $teams->getByEntry($this->entryId)) as $team) {
            $teams->save($team);
        }
        (new BookingSetupRepository($db))->save($setup);
        // the appointment objects go with the pool; a new pool gets new ones
        (new SlotObjectRepository($db))->deleteEntry($this->entryId);
        // for good, with its reservations (the trash is never emptied); like core only with "delete"
        try {
            if (!$this->dic->access()->checkAccess('delete', '', $poolRefId)) {
                throw new \RuntimeException('no delete permission');
            }
            $this->dic->repository()->internal()->domain()->deletion()->removeObjectsFromSystemByRefIds([$poolRefId], true);
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa: pool delete failed: ' . $e->getMessage());
        }
        $sent = $notify ? $this->notifyDelete($byUser) : 0;
        // the message belongs to the page where deleting was started
        $this->message('success', $this->txt('bks_delete_done') . ($sent > 0 ? ' ' . sprintf($this->txt('bks_delete_mails'), $sent) : ''), true);
        $this->ctrl->redirect($this->gui, 'bookingAdvanced');
        return '';
    }

    /**
     * ILIAS mail (sender: the person who deletes the pool) to everyone whose
     * appointments are gone, with the old appointment and the hint to book again.
     *
     * @param array<int, list<array{object: string, from: int, to: int}>> $byUser
     */
    private function notifyDelete(array $byUser): int
    {
        $entry = $this->gui->getEntry();
        if (\SchoolAdministration\Demo\Demo::isDemo($entry->objId)) {
            return 0;
        }
        $mail = new \ilMail((int) $this->dic->user()->getId());
        $sent = 0;
        foreach ($byUser as $userId => $appointments) {
            $login = (string) \ilObjUser::_lookupLogin($userId);
            if ($login === '') {
                continue;
            }
            $list = implode("\n", array_map(static fn(array $a) => '- ' . $a['object'], $appointments));
            $errors = $mail->enqueue(
                $login,
                '',
                '',
                sprintf($this->txt('bks_delete_mail_subject'), $entry->title),
                sprintf($this->txt('bks_delete_mail_body'), $entry->title, "\n\n" . $list . "\n\n"),
                []
            );
            if ($errors === []) {
                $sent++;
            }
        }
        return $sent;
    }

    /** Deleting the pool, away from open/update: own section at the end, plain link. */
    private function renderDangerZone(BookingSetup $setup): string
    {
        if (!$this->service->poolExists($setup)) {
            return '';
        }
        return '<a id="' . self::DANGER_ANCHOR . '"></a>' . $this->render($this->ui->panel()->standard($this->txt('bks_danger_zone'), [
            $this->ui->legacy('<p>' . $this->e($this->txt('bks_danger_zone_info')) . '</p>'),
            $this->ui->link()->standard($this->txt('bks_delete_button'), $this->ctrl->getLinkTarget($this->gui, 'confirmDeletePool')),
        ]));
    }

    /** The core list of the pool (no schedule: "Book" per appointment). */
    private function poolLink(BookingSetup $setup): string
    {
        return \ilLink::_getStaticLink($setup->poolRefId, 'book');
    }

    private function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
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
        return htmlspecialchars($value, ENT_QUOTES);
    }
}
