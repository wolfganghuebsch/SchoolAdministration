<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Calendar\CalendarSync;

/**
 * Brings the ILIAS calendar of all persons in line with the dates of the
 * modules (user decision 2026-12-17), e.g. after a deadline changed by
 * the cron job or a student list read in. Changes made in the object are
 * written at once; this job catches the rest. Every hour.
 */
final class CalendarJob extends \ilCronJob
{
    public const ID = 'xsa_calendar';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_cal');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_cal_info');
    }

    public function hasAutoActivation(): bool
    {
        return true;
    }

    public function hasFlexibleSchedule(): bool
    {
        return true;
    }

    public function getDefaultScheduleType(): CronJobScheduleType
    {
        return CronJobScheduleType::SCHEDULE_TYPE_IN_HOURS;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return 1;
    }

    public function run(): \ilCronJobResult
    {
        return CronRun::guard(self::ID, function (): \ilCronJobResult {
            global $DIC;
            $db = $DIC->database();
            \SchoolAdministration\Config\PluginName::updateCalendars(new \SchoolAdministration\Config\Settings(), $db);
            $sync = new CalendarSync($db, $this->plugin);
            $changed = 0;
            foreach (CalendarSync::objects($db) as $objId) {
                try {
                    $changed += $sync->syncObject($objId, true);
                } catch (\Throwable) {
                    // one object with a problem never stops the others
                }
            }
            // the tasks of the class books and the to-dos stand in the calendars and To-Dos of people who joined later
            $changed += (new \SchoolAdministration\Modules\ClassBook\Share\ClassShare($db, $this->plugin))->updateMembers();
            $changed += (new \SchoolAdministration\Todo\TodoService($db, $this->plugin))->updateMembers();
            $result = new \ilCronJobResult();
            $result->setStatus($changed > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_cal'), $changed));
            return $result;
        });
    }
}
