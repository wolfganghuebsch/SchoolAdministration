<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Cron\BookingMailsJob;
use SchoolAdministration\Cron\DeleteSourcesJob;

/**
 * "Data protection" > "Cron": status of the plugin's cron jobs (core cron
 * manager; they are switched on and off in Administration > System
 * settings and maintenance > Cron jobs).
 */
final class CronTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cron';
    }

    public function execute(string $action): string
    {
        return $this->cronStatus(DeleteSourcesJob::ID, $this->txt('cron_delete_sources'))
            . $this->cronStatus(BookingMailsJob::ID, $this->txt('cron_booking_mails'));
    }
}
