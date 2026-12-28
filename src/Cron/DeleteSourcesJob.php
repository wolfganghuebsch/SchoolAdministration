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
            $messages = [];
            $count = 0;
            if ($service->isEnabled()) {
                $count = $service->run();
                $messages[] = sprintf($this->plugin->txt('cron_result_deleted'), $count);
            } else {
                $messages[] = $this->plugin->txt('cron_result_retention_off');
            }
            // Absentismus has its own periods (Modules › Absentismus) and always runs,
            // also when the module is switched off (its data still exist)
            $absent = (new \SchoolAdministration\Modules\Absent\AbsentRetention($this->plugin, $DIC->database(), $DIC->resourceStorage()))->run();
            $count += $absent['cases'] + $absent['classes'];
            $messages[] = sprintf($this->plugin->txt('cron_result_absent_deleted'), $absent['cases'], $absent['classes']);
            // central class lists (Verwaltung › Klassenlisten): same period as Absentismus classes
            $absentSettings = new \SchoolAdministration\Modules\Absent\Config\AbsentSettings();
            $filed = \SchoolAdministration\School\FiledLetters::purge($DIC->database(), $DIC->resourceStorage(), $absentSettings);
            $count += $filed;
            $messages[] = sprintf($this->plugin->txt('cron_result_filed_deleted'), $filed);
            $lists = $absentSettings->keepOn()
                ? (new \SchoolAdministration\School\ClassListRetention($DIC->database(), $absentSettings->keepClassDays(), $DIC->resourceStorage()))->run()
                : 0;
            $count += $lists;
            $messages[] = sprintf($this->plugin->txt('cron_result_class_lists_deleted'), $lists);
            // Notenabfrage: a query is deleted its period after the deadline (also when the module is off)
            $grades = (new \SchoolAdministration\Modules\Grades\GradeRetention($this->plugin, $DIC->database()))->run();
            $count += $grades;
            $messages[] = sprintf($this->plugin->txt('cron_result_grades_deleted'), $grades);
            // Gefährdung der Versetzung: a conference is deleted its period after the conference date (also when the module is off)
            $promoRisk = (new \SchoolAdministration\Modules\PromoRisk\PromoRiskRetention($this->plugin, $DIC->database(), $DIC->resourceStorage()))->run();
            $count += $promoRisk;
            $messages[] = sprintf($this->plugin->txt('cron_result_pr_deleted'), $promoRisk);
            // Klassenbuch: a period after the school year the class left in (also when the module is off)
            $books = (new \SchoolAdministration\Modules\ClassBook\ClassBookRetention($this->plugin, $DIC->database()))->run();
            $count += $books;
            $messages[] = sprintf($this->plugin->txt('cron_result_cb_deleted'), $books);
            // accounts of the plugin: the period after the end of their access
            $accounts = (new \SchoolAdministration\Accounts\AccountRetention($DIC->database()))->run();
            $count += $accounts;
            $messages[] = sprintf($this->plugin->txt('cron_result_accounts_deleted'), $accounts);
            $result->setStatus($count > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(implode(' ', $messages));
            return $result;
        });
    }
}
