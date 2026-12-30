<?php

declare(strict_types=1);

/**
 * Repository object plugin "School Administration".
 *
 * Provides a repository object that hosts several modules
 * (first: trainer consultation day).
 */
class ilSchoolAdministrationPlugin extends ilRepositoryObjectPlugin implements ilCronJobProvider
{
    public const ID = 'xsa';
    public const PLUGIN_NAME = 'SchoolAdministration';

    public function getPluginName(): string
    {
        return self::PLUGIN_NAME;
    }

    public function txt(string $a_var): string
    {
        // the texts of the object type are read by ILIAS core through this method too
        $text = '';
        if (\SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience::textsForParents()) {
            // consultation day for parents: its own text where there is one ("-<key>-" is a missing variable)
            $key = $a_var . \SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience::TEXT_SUFFIX;
            $text = parent::txt($key);
            $text = str_starts_with($text, '-') && str_ends_with($text, $key . '-') ? '' : $text;
        }
        return \SchoolAdministration\Config\PluginName::fill($text !== '' ? $text : parent::txt($a_var));
    }

    protected function init(): void
    {
        // "To-dos" in the main bar, "Feedback" in the bar on top
        $this->provider_collection = new \SchoolAdministration\UI\MainBarProviders($this);
        // ILIAS finds the plugin classes (including src/) through its own
        // Composer class map after `composer du`. PhpSpreadsheet is part of
        // ILIAS core, so the plugin needs no Composer step of its own.
        // vendor/ only exists in development (tests).
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (!class_exists(\SchoolAdministration\Module\ModuleRegistry::class) && is_file($autoload)) {
            require_once $autoload;
        }
    }

    protected function afterUpdate(): void
    {
        $this->announceSetup();
    }

    protected function afterActivation(): void
    {
        $this->announceSetup();
    }

    /**
     * After "Update" and "Activate" in the list of plugins: a message with a
     * link if something has to be set up before teachers can work. Never stops
     * the update; nothing on the command line.
     */
    private function announceSetup(): void
    {
        global $DIC;
        if (PHP_SAPI === 'cli' || !isset($DIC['tpl'])) {
            return;
        }
        try {
            $missing = array_filter(
                (new \SchoolAdministration\Config\ConfigCheck($DIC->database(), $this))->run(),
                static fn(array $f): bool => $f['setup']
            );
            $link = \SchoolAdministration\Config\ConfigLink::to('check_show');
            if ($missing === [] || $link === null) {
                return;
            }
            // read anew: the language loaded for this page does not know the texts of the new version yet
            $lang = new ilLanguage($DIC->language()->getLangKey());
            $prefix = $this->getLanguageHandler()->getPrefix();
            $lang->loadLanguageModule($prefix);
            $text = static fn(string $key): string => htmlspecialchars(
                \SchoolAdministration\Config\PluginName::fill($lang->txt($prefix . '_' . $key)),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            $DIC->ui()->mainTemplate()->setOnScreenMessage(
                'info',
                $text('setup_after_update') . ' <a href="' . htmlspecialchars($link, ENT_QUOTES) . '">' . $text('setup_after_update_link') . '</a>',
                true
            );
        } catch (\Throwable $e) {
            $DIC->logger()->root()->warning('xsa: check after the update failed: ' . $e->getMessage());
        }
    }

    /**
     * Uninstalling deletes every class with all its data. While there is
     * any, it has to be allowed first in the plugin administration (proposal
     * accepted by the user 2026-12-27). ILIAS shows the message of the exception.
     */
    protected function beforeUninstallCustom(): bool
    {
        global $DIC;
        if (!(new \SchoolAdministration\Config\UninstallGuard($DIC->database()))->mayUninstall(time())) {
            throw new RuntimeException($this->txt('uninstall_blocked'));
        }
        return true;
    }

    protected function uninstallCustom(): void
    {
        global $DIC;
        $db = $DIC->database();
        foreach (self::ownTables() as $table) {
            if ($db->tableExists($table)) {
                $db->dropTable($table);
            }
            if ($db->tableExists($table . '_seq')) {
                $db->dropSequence($table);
            }
        }
        (new \SchoolAdministration\Config\Settings())->deleteAll();
    }

    /**
     * All tables the plugin ever created: read from sql/dbupdate.php, so
     * the list never misses a new table.
     *
     * @return list<string>
     */
    public static function ownTables(): array
    {
        $steps = (string) file_get_contents(dirname(__DIR__) . '/sql/dbupdate.php');
        preg_match_all("/createTable\\(\\s*'(xsa_[a-z0-9_]+)'/", $steps, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * Core events this plugin listens to (plugin.xml): an object went to
     * the trash. Never breaks the deletion of core: errors are logged.
     */
    public function handleEvent(string $a_component, string $a_event, array $a_parameter): void
    {
        if ($a_component !== \SchoolAdministration\Hub\TrashPurge::EVENT_COMPONENT || $a_event !== \SchoolAdministration\Hub\TrashPurge::EVENT) {
            return;
        }
        global $DIC;
        try {
            (new \SchoolAdministration\Hub\TrashPurge($DIC, $this))->run();
        } catch (\Throwable $e) {
            $DIC->logger()->root()->error('xsa: purge after moving to the trash failed: ' . $e->getMessage());
        }
    }

    public function allowCopy(): bool
    {
        return true;
    }

    public function getCronJobInstances(): array
    {
        return [
            new \SchoolAdministration\Cron\DeleteSourcesJob($this),
            new \SchoolAdministration\Cron\BookingMailsJob($this),
            new \SchoolAdministration\Cron\AbsentReminderJob($this),
            new \SchoolAdministration\Cron\GradeReminderJob($this),
            new \SchoolAdministration\Cron\PollJob($this),
            new \SchoolAdministration\Cron\AccountLinkJob($this),
            new \SchoolAdministration\Cron\SubmissionReminderJob($this),
            new \SchoolAdministration\Cron\CalendarJob($this),
            new \SchoolAdministration\Cron\EventJob($this),
            new \SchoolAdministration\Cron\TodoJob($this),
            new \SchoolAdministration\Cron\FeedbackJob($this),
            new \SchoolAdministration\Cron\ClassBookDeadlineJob($this),
            new \SchoolAdministration\Cron\ClassBookBackupJob($this),
        ];
    }

    public function getCronJobInstance(string $jobId): ilCronJob
    {
        if ($jobId === \SchoolAdministration\Cron\DeleteSourcesJob::ID) {
            return new \SchoolAdministration\Cron\DeleteSourcesJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\BookingMailsJob::ID) {
            return new \SchoolAdministration\Cron\BookingMailsJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\AbsentReminderJob::ID) {
            return new \SchoolAdministration\Cron\AbsentReminderJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\GradeReminderJob::ID) {
            return new \SchoolAdministration\Cron\GradeReminderJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\CalendarJob::ID) {
            return new \SchoolAdministration\Cron\CalendarJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\SubmissionReminderJob::ID) {
            return new \SchoolAdministration\Cron\SubmissionReminderJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\AccountLinkJob::ID) {
            return new \SchoolAdministration\Cron\AccountLinkJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\ClassBookDeadlineJob::ID) {
            return new \SchoolAdministration\Cron\ClassBookDeadlineJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\ClassBookBackupJob::ID) {
            return new \SchoolAdministration\Cron\ClassBookBackupJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\FeedbackJob::ID) {
            return new \SchoolAdministration\Cron\FeedbackJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\TodoJob::ID) {
            return new \SchoolAdministration\Cron\TodoJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\EventJob::ID) {
            return new \SchoolAdministration\Cron\EventJob($this);
        }
        if ($jobId === \SchoolAdministration\Cron\PollJob::ID) {
            return new \SchoolAdministration\Cron\PollJob($this);
        }
        throw new OutOfBoundsException('Unknown cron job: ' . $jobId);
    }
}
