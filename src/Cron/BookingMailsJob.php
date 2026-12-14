<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Modules\TrainerConsultationDay\Notify\BookingNotifier;

/**
 * Every 10 minutes: booking and cancellation confirmations for bookings
 * made in the core booking pool list (the pool raises no event), and the
 * reminder before the consultation day (once per trainer, from 8 o'clock).
 * Bookings in the plugin's booking view are confirmed at once.
 */
final class BookingMailsJob extends \ilCronJob
{
    public const ID = 'xsa_booking_mails';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_booking_mails');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_booking_mails_info');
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
        return CronJobScheduleType::SCHEDULE_TYPE_IN_MINUTES;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return 10;
    }

    public function run(): \ilCronJobResult
    {
        return CronRun::guard(self::ID, function (): \ilCronJobResult {
            global $DIC;
            $result = new \ilCronJobResult();
            $mails = 0;
            $entries = BookingNotifier::activeEntries($DIC->database());
            foreach ($entries as $entry) {
                BookingNotifier::quietly(function () use ($DIC, $entry, &$mails) {
                    $mails += (new BookingNotifier($DIC->database(), $this->plugin, $entry))->run();
                });
            }
            $result->setStatus($mails > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_mails'), count($entries), $mails));
            return $result;
        });
    }
}
