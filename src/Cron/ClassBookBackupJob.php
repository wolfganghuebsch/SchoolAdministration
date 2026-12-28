<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\ClassBook\Backup\BackupPassword;
use SchoolAdministration\Modules\ClassBook\Backup\ClassBookBackup;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;

/**
 * Backup of the class books (user messages 2026-12-27): runs daily, sends
 * once a month to every class teacher with a password for her backups.
 * Nothing while the module or the monthly mail is off.
 */
final class ClassBookBackupJob extends \ilCronJob
{
    public const ID = 'xsa_cb_backup';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_cb_backup');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_cb_backup_info');
    }

    public function hasAutoActivation(): bool
    {
        return true;
    }

    public function hasFlexibleSchedule(): bool
    {
        return false;
    }

    public function getDefaultScheduleType(): CronJobScheduleType
    {
        return CronJobScheduleType::SCHEDULE_TYPE_DAILY;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return null;
    }

    public function run(): \ilCronJobResult
    {
        return CronRun::guard(self::ID, function (): \ilCronJobResult {
            global $DIC;
            $result = new \ilCronJobResult();
            $done = ModuleRegistry::isEnabled(ClassBookModule::ID)
                ? (new ClassBookBackup($this->plugin, $DIC->database(), BackupPassword::create()))->run()
                : ['mails' => 0, 'failed' => 0];
            $result->setStatus(match (true) {
                $done['failed'] > 0 => \ilCronJobResult::STATUS_FAIL,
                $done['mails'] > 0 => \ilCronJobResult::STATUS_OK,
                default => \ilCronJobResult::STATUS_NO_ACTION,
            });
            $result->setMessage(sprintf($this->plugin->txt('cron_result_cb_backup'), $done['mails'], $done['failed']));
            return $result;
        });
    }
}
