<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Config\RetentionService;
use SchoolAdministration\Config\Settings;

/**
 * Daily cron job: deletes uploaded data sources a configured number of days
 * after the consultation day (plugin configuration, tab "Data protection").
 */
final class DeleteSourcesJob extends \ilCronJob
{
    public const ID = 'xsa_delete_sources';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_delete_sources');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_delete_sources_info');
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
            $service = new RetentionService(new Settings(), $DIC->database());
            if (!$service->isEnabled()) {
                $result->setStatus(\ilCronJobResult::STATUS_NO_ACTION);
                $result->setMessage($this->plugin->txt('cron_result_retention_off'));
                return $result;
            }
            $count = $service->run();
            $result->setStatus($count > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_deleted'), $count));
            return $result;
        });
    }
}
