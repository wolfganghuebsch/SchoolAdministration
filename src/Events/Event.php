<?php

declare(strict_types=1);

namespace SchoolAdministration\Events;

/**
 * One appointment of tab "Termine" (user decision 2026-12-18). Start and
 * end are unix times; an all-day appointment holds the days at 00:00 UTC
 * (like core ilDate).
 */
final class Event
{
    public function __construct(
        public readonly int $id,
        public readonly int $objId,
        public readonly string $title,
        public readonly string $location,
        public readonly string $description,
        public readonly bool $fullday,
        public readonly int $start,
        public readonly int $end,
        /** 0 = no reminder mail */
        public readonly int $remindDays,
        public readonly bool $reminded,
        public readonly int $createdBy
    ) {
    }

    public function startDate(): \ilDateTime
    {
        return $this->fullday ? new \ilDate($this->start, IL_CAL_UNIX) : new \ilDateTime($this->start, IL_CAL_UNIX);
    }

    public function endDate(): \ilDateTime
    {
        return $this->fullday ? new \ilDate($this->end, IL_CAL_UNIX) : new \ilDateTime($this->end, IL_CAL_UNIX);
    }

    /** First day (Y-m-d, server time). */
    public function day(): string
    {
        return $this->fullday ? gmdate('Y-m-d', $this->start) : date('Y-m-d', $this->start);
    }

    /** Last day (Y-m-d, server time). */
    public function lastDay(): string
    {
        $end = max($this->start, $this->end);
        return $this->fullday ? gmdate('Y-m-d', $end) : date('Y-m-d', $end);
    }

    public function isPast(string $today): bool
    {
        return $this->lastDay() < $today;
    }

    /** The reminder goes once, from "… Tage vorher" until the day itself. */
    public function reminderDue(string $today): bool
    {
        if ($this->remindDays <= 0 || $this->reminded || $this->day() < $today) {
            return false;
        }
        return date('Y-m-d', (int) strtotime($this->day() . ' -' . $this->remindDays . ' days')) <= $today;
    }

    /** "12.01.2027" / "12.01.2027 08:00–09:30" / "12.01.–14.01.2027" in server time (mails). */
    public function periodText(): string
    {
        if ($this->fullday) {
            $first = $this->day();
            $last = $this->lastDay();
            return $first === $last
                ? date('d.m.Y', (int) strtotime($first))
                : date('d.m.Y', (int) strtotime($first)) . '–' . date('d.m.Y', (int) strtotime($last));
        }
        $end = max($this->start, $this->end);
        return date('Y-m-d', $this->start) === date('Y-m-d', $end)
            ? date('d.m.Y H:i', $this->start) . '–' . date('H:i', $end)
            : date('d.m.Y H:i', $this->start) . '–' . date('d.m.Y H:i', $end);
    }
}
