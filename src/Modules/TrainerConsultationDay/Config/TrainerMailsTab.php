<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Cron\BookingMailsJob;

/**
 * Module tab "Trainer consultation day" > "Mails": the installation-wide
 * part of the booking mails (cron job for reminders and bookings made in
 * the core pool list). Mail texts and switches are set per consultation
 * day (Settings > Notifications), not here.
 */
final class TrainerMailsTab extends ConfigTab
{
    public function getId(): string
    {
        return 'trainermails';
    }

    public function execute(string $action): string
    {
        return $this->cronStatus(BookingMailsJob::ID, $this->txt('cron_booking_mails'))
            . '<p>' . $this->e($this->txt('cron_booking_mails_info')) . '</p>';
    }
}
