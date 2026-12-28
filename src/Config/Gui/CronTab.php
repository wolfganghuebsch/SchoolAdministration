<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Cron\BookingMailsJob;
use SchoolAdministration\Cron\DeleteSourcesJob;

/**
 * "Data protection": general, no module settings (they are in the modules,
 * user decision 2026-12-16); status of the plugin's cron jobs (core cron
 * manager; they are switched on and off in Administration > System
 * settings and maintenance > Cron jobs).
 */
final class CronTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cron';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return \SchoolAdministration\UI\Intro::html($this->plugin, 'cfg_intro_cron')
            . $this->cronStatus(DeleteSourcesJob::ID, $this->txt('cron_delete_sources'))
            . $this->cronStatus(BookingMailsJob::ID, $this->txt('cron_booking_mails'))
            . $this->cronStatus(\SchoolAdministration\Cron\AbsentReminderJob::ID, $this->txt('cron_abs_reminders'))
            . $this->cronStatus(\SchoolAdministration\Cron\GradeReminderJob::ID, $this->txt('cron_grd_reminders'));
    }
}
