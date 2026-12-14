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

    protected function init(): void
    {
        // ILIAS finds the plugin classes (including src/) through its own
        // Composer class map after `composer du`. PhpSpreadsheet is part of
        // ILIAS core, so the plugin needs no Composer step of its own.
        // vendor/ only exists in development (tests).
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (!class_exists(\SchoolAdministration\Module\ModuleRegistry::class) && is_file($autoload)) {
            require_once $autoload;
        }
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
        throw new OutOfBoundsException('Unknown cron job: ' . $jobId);
    }
}
