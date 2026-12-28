<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\ClassBook\ClassBookDeadline;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;

/**
 * Daily cron job of the module "Klassenbuch" (user messages 2026-12-27):
 * absences still open after the deadline become unexcused, the students are
 * told once. Nothing while the module or the deadline is off.
 */
final class ClassBookDeadlineJob extends \ilCronJob
{
    public const ID = 'xsa_cb_deadline';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_cb_deadline');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_cb_deadline_info');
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
                ? (new ClassBookDeadline($this->plugin, $DIC->database()))->run()
                : ['days' => 0, 'mails' => 0];
            $result->setStatus($done['days'] > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_cb_deadline'), $done['days'], $done['mails']));
            return $result;
        });
    }
}
