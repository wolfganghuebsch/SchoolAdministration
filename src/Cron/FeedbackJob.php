<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Feedback\Notice;

/**
 * Daily cron job of "Rückmeldungen" (user question 2026-12-29): one mail to
 * the persons chosen there, only if something new came since the last one.
 */
final class FeedbackJob extends \ilCronJob
{
    public const ID = 'xsa_feedback';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_feedback');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_feedback_info');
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
            $mailed = (new Notice($DIC->database(), $this->plugin))->mail();
            $result = new \ilCronJobResult();
            $result->setStatus($mailed > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_feedback'), $mailed));
            return $result;
        });
    }
}
