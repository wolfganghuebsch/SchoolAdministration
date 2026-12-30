<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Accounts\AccountRetention;
use SchoolAdministration\HelpChat\HelpChat;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Absent\Data\ContactRepository;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\Stage;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\Modules\Grades\Data\ScaleRepository;
use SchoolAdministration\Modules\PromoRisk\Data\LevelRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrTemplateRepository;

/**
 * System › "Konfiguration prüfen" (user decision 2026-12-17): what is
 * missing in the plugin administration, hints and tips, each with the
 * place to fix it. Only reads; changes nothing.
 */
final class ConfigCheck
{
    public const MISSING = 'missing';
    public const HINT = 'hint';
    public const TIP = 'tip';

    /** Cron jobs of the plugin and the module they belong to ('' = always needed). */
    private const JOBS = [
        'xsa_delete_sources' => '',
        'xsa_calendar' => '',
        'xsa_todos' => '',
        'xsa_feedback' => '',
        'xsa_accounts' => '',
        'xsa_polls' => '',
        'xsa_booking_mails' => 'trainerday',
        'xsa_abs_reminders' => 'absent',
        'xsa_grd_reminders' => 'grades',
        'xsa_sbm_reminders' => 'submissions',
        'xsa_cb_deadline' => 'classbook',
        'xsa_cb_backup' => 'classbook',
    ];

    /** @var list<array{level: string, text: string, tab: string, setup: bool}> */
    private array $findings = [];

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    /** @return list<array{level: string, text: string, tab: string, setup: bool}> most important first; "setup": nobody can work before (SetupBox) */
    public function run(): array
    {
        $this->findings = [];
        $this->server();
        $this->general();
        $this->modules();
        $this->cron();
        $order = [self::MISSING => 0, self::HINT => 1, self::TIP => 2];
        usort($this->findings, static fn(array $a, array $b): int => $order[$a['level']] <=> $order[$b['level']]);
        return $this->findings;
    }

    /** @param string $tab sub tab ("areas") or command ("areas_create", button text chk_open_<command>), '' = no button */
    private function add(string $level, string $text, string $tab, bool $setup = false): void
    {
        $this->findings[] = ['level' => $level, 'text' => $text, 'tab' => $tab, 'setup' => $setup];
    }

    private function txt(string $key, string|int ...$args): string
    {
        return $args === [] ? $this->plugin->txt($key) : sprintf($this->plugin->txt($key), ...$args);
    }

    private function server(): void
    {
        $missing = array_filter(Requirements::check(), static fn(array $r): bool => $r['required'] && !$r['found']);
        if (in_array('server', array_column($missing, 'group'), true)) {
            $this->add(self::MISSING, $this->txt('chk_server'), 'system', true);
        }
        // the cron jobs: ILIAS switches new ones on at its next cron run
        if (in_array('ilias', array_column($missing, 'group'), true)) {
            $this->add(self::MISSING, $this->txt('chk_cron_off'), 'system', true);
        }
    }

    private function general(): void
    {
        $roles = new EntityRoleRepository($this->db);
        if ($roles->getRoles(Entity::TEACHERS) === []) {
            $this->add(self::MISSING, $this->txt('chk_role_teachers'), 'roles', true);
        }
        if ($roles->getRoles(Entity::MANAGEMENT) === []) {
            $this->add(self::HINT, $this->txt('chk_role_management'), 'roles');
        }
        $this->groupTab($roles);
        $todoArea = \SchoolAdministration\Todo\TodoGroups::area();
        if ($todoArea > 0 && !\SchoolAdministration\Todo\TodoGroups::isAlive($todoArea)) {
            $this->add(self::MISSING, $this->txt('chk_todo_area'), 'areas');
        }
        if (HelpChat::isOn()) {
            if (!HelpChat::isReady()) {
                $this->add(self::MISSING, $this->txt('chk_helpchat_ready'), 'helpchat');
            }
            if (HelpChat::iliasHelp() === [] && HelpChat::chosenManuals() === []) {
                $this->add(self::HINT, $this->txt('chk_helpchat_manual'), 'helpchat');
            }
        }
        $settings = new Settings();
        if (trim($settings->get('school_name')) === '' || trim($settings->get(PublicLinks::LETTER_ADDRESS_SETTING)) === '') {
            $this->add(self::HINT, $this->txt('chk_letter_details'), 'letterdetails');
        }
        if ((new LetterTemplateRepository($this->db, \SchoolAdministration\School\Letterhead::MODULE))->getAll() === []) {
            $this->add(self::HINT, $this->txt('chk_letterhead'), 'letterdetails');
        }
        $set = $this->db->query("SELECT COUNT(*) n FROM xsa_map_pattern WHERE school = 1 AND module = 'absent'");
        if ((int) ($this->db->fetchAssoc($set)['n'] ?? 0) === 0) {
            $this->add(self::MISSING, $this->txt('chk_formats'), 'absprofiles', true);
        }
        $forms = new SchoolFormRepository($this->db);
        $all = $forms->all();
        if ($all === []) {
            $this->add(self::HINT, $this->txt('chk_tracks'), 'tracks');
        }
        foreach ($all as $id => $title) {
            if ($forms->profileId($id) === 0) {
                $this->add(self::MISSING, $this->txt('chk_track_format', $title), 'tracks');
            }
        }
        // the switch is in Modules › Sprechtag › Aufbewahrung (tab "privacy")
        if (ModuleRegistry::isEnabled('trainerday') && !(new Settings())->getBool('retention_enabled', true)) {
            $this->add(self::TIP, $this->txt('chk_retention_off'), 'privacy');
        }
        if (ModuleRegistry::isEnabled('trainerday') && !(new AccountRetention($this->db))->isEnabled()) {
            $this->add(self::TIP, $this->txt('chk_account_retention_off'), 'privacy');
        }
    }

    /** Tab "Schulias" of groups and courses: the small second plugin, the folder and its permissions. */
    private function groupTab(EntityRoleRepository $roles): void
    {
        global $DIC;
        $placement = \SchoolAdministration\Hub\Placement::instance();
        $active = $DIC['component.repository']->hasActivatedPlugin('xsatab');
        if (!$placement->inRepository() && !($placement->hasTab() && $active)) {
            $this->add(self::MISSING, $this->txt($placement->hasTab() ? 'chk_place_tab' : 'chk_place_none'), 'areas', true);
            return;
        }
        if (!$placement->hasTab()) {
            return;
        }
        if (!$active) {
            $this->add(self::TIP, $this->txt('chk_group_tab'), '');
            return;
        }
        if (TabPlugin::isOutdated()) {
            $this->add(self::MISSING, $this->txt('chk_tab_outdated'), '', true);
        }
        $folder = (new \SchoolAdministration\Hub\GroupSetup($DIC))->folder();
        if ($folder === 0) {
            $this->add(self::MISSING, $this->txt('chk_class_folder'), 'areas_create', true);
            return;
        }
        $without = count(array_filter((new \SchoolAdministration\Hub\GroupSetup($DIC))->objects(), static fn(array $o): bool => $o['group'] === 0));
        if ($without > 0) {
            $this->add(self::TIP, $this->txt('chk_unassigned', (string) $without), 'assign');
        }
        $access = new AreaAccessService($this->db, $DIC->rbac()->review(), $DIC->rbac()->admin());
        $needed = $roles->getRoles(Entity::TEACHERS);
        // companies and parents open the consultation day in the object, so they must get through the folder
        if (ModuleRegistry::isEnabled('trainerday')) {
            $needed = array_unique([...$needed, ...$roles->getRoles(Entity::COMPANIES), ...$roles->getRoles(Entity::PARENTS)]);
        }
        foreach ($needed as $roleId) {
            if (!$access->hasAccess($roleId, $folder)) {
                $this->add(self::MISSING, $this->txt('chk_class_folder_read', \ilObject::_lookupTitle($roleId)), 'areas_rights', true);
            }
        }
    }

    private function modules(): void
    {
        $enabled = array_values(array_filter(ModuleRegistry::ids(), static fn(string $id): bool => ModuleRegistry::isEnabled($id)));
        if ($enabled === []) {
            $this->add(self::MISSING, $this->txt('chk_no_module'), 'modules', true);
            return;
        }
        $forms = new SchoolFormRepository($this->db);
        $all = $forms->all();
        if (in_array('trainerday', $enabled, true)) {
            if ((new LetterTemplateRepository($this->db, 'trainerday'))->getAll() === []) {
                $this->add(self::MISSING, $this->txt('chk_tcd_template'), 'templatestrainerday');
            }
            $set = $this->db->query('SELECT COUNT(*) n FROM xsa_entity_home');
            if ((int) ($this->db->fetchAssoc($set)['n'] ?? 0) === 0) {
                $this->add(self::TIP, $this->txt('chk_home_area'), 'areas');
            }
            $roles = new EntityRoleRepository($this->db);
            if ($roles->getRoles(Entity::COMPANIES) === [] && $roles->getRoles(Entity::PARENTS) === []) {
                $this->add(self::MISSING, $this->txt('chk_role_external'), 'roles');
            }
            $this->externalAccounts();
        }
        if (in_array('absent', $enabled, true)) {
            $stages = new StageRepository($this->db);
            foreach ($all as $id => $title) {
                $list = array_merge($stages->forForm($id, Stage::MINOR), $stages->forForm($id, Stage::ADULT));
                if ($list === []) {
                    $this->add(self::MISSING, $this->txt('chk_abs_steps', $title), 'absforms');
                    continue;
                }
                foreach ($list as $stage) {
                    if ($stage->kind === Stage::KIND_LETTER && $stage->templateId === 0) {
                        $this->add(self::MISSING, $this->txt('chk_abs_step_template', $stage->title, $title), 'absforms');
                    }
                }
            }
            if ((new ContactRepository($this->db))->contacts() === []) {
                $this->add(self::TIP, $this->txt('chk_abs_contacts'), 'abscontacts');
            }
        }
        if (in_array('grades', $enabled, true)) {
            if ((new ScaleRepository($this->db))->all() === []) {
                $this->add(self::TIP, $this->txt('chk_grd_scales'), 'grdscales');
            } else {
                foreach ($all as $id => $title) {
                    if ($forms->scaleId($id) === 0) {
                        $this->add(self::TIP, $this->txt('chk_track_scale', $title), 'tracks');
                    }
                }
            }
        }
        if (in_array('promorisk', $enabled, true)) {
            $levels = new LevelRepository($this->db);
            $templates = new PrTemplateRepository($this->db);
            foreach ($all as $id => $title) {
                // no blue letters at a vocational school
                if ($forms->kind($id) === \SchoolAdministration\School\FullTime::VOCATIONAL) {
                    continue;
                }
                if ($levels->forTrack($id) === []) {
                    $this->add(self::HINT, $this->txt('chk_pr_levels', $title), 'tracks');
                }
                foreach (PrTemplateRepository::GROUPS as $group) {
                    if ($templates->templateId($id, $group) === 0) {
                        $this->add(self::MISSING, $this->txt('chk_pr_template_' . $group, $title), 'prtracks');
                    }
                }
            }
        }
        if (in_array('submissions', $enabled, true)) {
            $set = $this->db->query('SELECT COUNT(*) n FROM xsa_sbm_sheet');
            if ((int) ($this->db->fetchAssoc($set)['n'] ?? 0) === 0) {
                $this->add(self::TIP, $this->txt('chk_sbm_sheets'), 'sbmsheets');
            }
        }
    }

    /**
     * Two ILIAS settings that quietly stop what the consultation day
     * promises: a role that may not receive mails gets no confirmations,
     * and the password change at the first login overrules the plugin.
     */
    private function externalAccounts(): void
    {
        global $DIC;
        $mail = \ilMailGlobalServices::getMailObjectRefId();
        $allowed = \ilRbacReview::_getOperationIdByName('internal_mail');
        $roles = new EntityRoleRepository($this->db);
        foreach (array_unique([...$roles->getRoles(Entity::COMPANIES), ...$roles->getRoles(Entity::PARENTS)]) as $roleId) {
            if (!in_array($allowed, array_map('intval', $DIC->rbac()->review()->getActiveOperationsOfRole($mail, $roleId)), true)) {
                $this->add(self::MISSING, $this->txt('chk_external_mail', \ilObject::_lookupTitle($roleId)), 'roles_mail', true);
            }
        }
        if ((new AccountDefaults())->skipPassword() && \ilSecuritySettings::_getInstance()->isPasswordChangeOnFirstLoginEnabled()) {
            $this->add(self::HINT, $this->txt('chk_first_password'), 'accounts');
        }
    }

    private function cron(): void
    {
        $titles = [];
        foreach ($this->plugin->getCronJobInstances() as $job) {
            $titles[$job->getId()] = $job->getTitle();
        }
        $lastRun = 0;
        $active = 0;
        foreach (self::JOBS as $jobId => $module) {
            if (!isset($titles[$jobId]) || ($module !== '' && !ModuleRegistry::isEnabled($module))) {
                continue;
            }
            $set = $this->db->queryF('SELECT job_status, job_result_ts FROM cron_job WHERE job_id = %s', ['text'], [$jobId]);
            $row = $this->db->fetchAssoc($set);
            if (!$row || (int) $row['job_status'] !== 1) {
                $this->add(self::HINT, $this->txt('chk_cron_inactive', $titles[$jobId]), '');
                continue;
            }
            $active++;
            $lastRun = max($lastRun, (int) ($row['job_result_ts'] ?? 0));
        }
        if ($active > 0 && $lastRun === 0) {
            $this->add(self::MISSING, $this->txt('chk_cron_never'), '');
        } elseif ($lastRun > 0 && $lastRun < time() - 2 * 86400) {
            $this->add(self::MISSING, $this->txt('chk_cron_not_running', date('d.m.Y H:i', $lastRun)), '');
        }
    }
}
