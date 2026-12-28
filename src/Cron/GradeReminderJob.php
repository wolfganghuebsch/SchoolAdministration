<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradeMailer;
use SchoolAdministration\Modules\Grades\GradeSettings;
use SchoolAdministration\Modules\Grades\GradesModule;

/**
 * Daily cron job of the module Notenabfrage: "Tage vorher" (before "Noten eintragen bis") before the
 * deadline, the invited teachers who still miss grades get one reminder,
 * from the account of the creator (it shows in her "Gesendet"). Once per
 * deadline; never a student's name. Nothing while the module or the
 * setting is off.
 */
final class GradeReminderJob extends \ilCronJob
{
    public const ID = 'xsa_grd_reminders';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_grd_reminders');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_grd_reminders_info');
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
            $result = new \ilCronJobResult();
            $settings = new GradeSettings();
            if (!$settings->cronOn() || !ModuleRegistry::isEnabled(GradesModule::ID)) {
                $result->setStatus(\ilCronJobResult::STATUS_NO_ACTION);
                $result->setMessage($this->plugin->txt('cron_result_grd_off'));
                return $result;
            }
            $sent = $this->remind($settings);
            $result->setStatus($sent > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_grd_sent'), $sent));
            return $result;
        });
    }

    /** @return int queries reminded */
    private function remind(GradeSettings $settings): int
    {
        global $DIC;
        $db = $DIC->database();
        $repo = new QueryRepository($db);
        $entries = new EntryRepository($db);
        $mailer = new GradeMailer($db, $this->plugin);
        $sent = 0;
        foreach ($repo->dueReminders($settings->remindDays(), date('Y-m-d')) as $entryId) {
            $query = $repo->get($entryId);
            $entry = $entries->get($entryId, $entries->objIdOf($entryId));
            $refId = $entry !== null && $entry->module === GradesModule::ID ? $this->refId($entry->objId) : 0;
            if ($query === null || $refId === 0 || \ilObjUser::_lookupLogin($query->createdBy) === '' || !$entry->online) {
                continue;
            }
            // remember the run also when nobody misses grades: one reminder per deadline
            $repo->setReminded($entryId, time());
            \SchoolAdministration\Modules\Grades\StudentSync::run($db, $entry->objId, $entryId);
            $missing = $repo->missingByMember($query);
            if ($missing !== [] && $mailer->remind($query->createdBy, $entry, $query, $refId, $missing) !== []) {
                $sent++;
            }
        }
        return $sent;
    }

    private function refId(int $objId): int
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return (int) $refId;
            }
        }
        return 0;
    }
}
