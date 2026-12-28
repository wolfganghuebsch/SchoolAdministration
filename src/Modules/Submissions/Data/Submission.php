<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

/**
 * One submission ("Abgabe", one entry of the module): what the students
 * hand in on paper or in cash until a date (e.g. Kopiergeld, a signed
 * consent). The teacher ticks who has handed it in; the others get a
 * reminder every few days until the deadline (user decision 2026-12-17).
 */
final class Submission
{
    public function __construct(
        public readonly int $entryId,
        public int $createdBy,
        public ?string $deadline = null,
        public int $remindDays = 0,
        public int $reminded = 0,
        public bool $parents = false,
        public string $fileRid = '',
        public int $sent = 0
    ) {
    }

    /** Reminders run until the end of the deadline day. */
    public function isOpen(string $today): bool
    {
        return $this->deadline === null || $today <= $this->deadline;
    }

    /**
     * The automatic reminder is due: announced, reminders on, deadline not
     * passed, and the last mail (announcement or reminder) at least
     * "alle … Tage" ago (calendar days).
     */
    public function reminderDue(string $today): bool
    {
        if ($this->sent === 0 || $this->remindDays <= 0 || !$this->isOpen($today)) {
            return false;
        }
        $last = max($this->sent, $this->reminded);
        $next = (new \DateTimeImmutable('@' . $last))->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify('+' . $this->remindDays . ' days')->format('Y-m-d');
        return $today >= $next;
    }
}
