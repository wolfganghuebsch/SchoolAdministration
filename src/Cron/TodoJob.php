<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Todo\TodoMailer;

/**
 * Daily cron job of the to-dos (user decision 2026-12-29): the mail the day
 * before, once per to-do (again after its date changed), to who is not done.
 */
final class TodoJob extends \ilCronJob
{
    public const ID = 'xsa_todos';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_todos');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_todos_info');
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
            $mailed = (new TodoMailer($DIC->database(), $this->plugin))->remind(date('Y-m-d'));
            $result = new \ilCronJobResult();
            $result->setStatus($mailed > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_todos'), $mailed));
            return $result;
        });
    }
}
