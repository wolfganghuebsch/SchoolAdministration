<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

/**
 * Slots of the consultation day in the format of the core booking
 * schedule (ilBookingSchedule::setDefinitionBySlots: "13:30-13:50" =>
 * weekdays). Only whole slots inside the time window.
 */
final class SlotPlan
{
    private const DAYS = ['su', 'mo', 'tu', 'we', 'th', 'fr', 'sa'];

    /** @return list<string> e.g. ["13:30-13:50", "13:50-14:10"] */
    public static function slots(string $start, string $end, int $minutes): array
    {
        $from = self::toMinutes($start);
        $to = self::toMinutes($end);
        if ($minutes <= 0 || $to <= $from) {
            return [];
        }
        $slots = [];
        for ($t = $from; $t + $minutes <= $to; $t += $minutes) {
            $slots[] = self::time($t) . '-' . self::time($t + $minutes);
        }
        return $slots;
    }

    /** Weekday key of the core schedule ("mo", ...) of a date (Y-m-d). */
    public static function weekday(string $date): string
    {
        return self::DAYS[(int) date('w', (int) strtotime($date . ' 00:00:00'))];
    }

    /**
     * Definition by slots for ilBookingSchedule::setDefinitionBySlots().
     *
     * @return array<string, list<string>>
     */
    public static function definition(string $date, string $start, string $end, int $minutes): array
    {
        $day = self::weekday($date);
        $definition = [];
        foreach (self::slots($start, $end, $minutes) as $slot) {
            $definition[$slot] = [$day];
        }
        return $definition;
    }

    private static function toMinutes(string $time): int
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');
        return (int) $h * 60 + (int) $m;
    }

    private static function time(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
