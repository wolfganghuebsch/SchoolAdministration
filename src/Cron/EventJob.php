<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Events\EventMailer;
use SchoolAdministration\Events\EventRepository;

/**
 * Daily cron job of tab "Termine" (user decision 2026-12-18): the reminder
 * mail "… Tage vorher", once per appointment (again after its date
 * changed), to the members of the linked groups/courses.
 */
final class EventJob extends \ilCronJob
{
    public const ID = 'xsa_events';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_events');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_events_info');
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
            $db = $DIC->database();
            $repo = new EventRepository($db);
            $mailer = new EventMailer($db, $this->plugin);
            $today = date('Y-m-d');
            $mailed = 0;
            foreach ($repo->withReminder() as $event) {
                if (!$event->reminderDue($today) || !\ilObject::_exists($event->objId) || !$this->inUse($event->objId)) {
                    continue;
                }
                // demo objects behave as if sent
                if (\SchoolAdministration\Demo\Demo::isDemo($event->objId)) {
                    $repo->setReminded($event->id);
                    continue;
                }
                // marked only when the mail went out: a group linked later still gets it
                if ($mailer->remind($event) > 0) {
                    $repo->setReminded($event->id);
                    $mailed++;
                }
            }
            $result = new \ilCronJobResult();
            $result->setStatus($mailed > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_events'), $mailed));
            return $result;
        });
    }

    /** The object has a reference outside the trash. */
    private function inUse(int $objId): bool
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return true;
            }
        }
        return false;
    }
}
