<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/** A procedure ("Verfahren") of one student of a class. */
final class Procedure
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';
    /** "Ruht": still running (no second procedure), but no reminders and not "to do". */
    public const PAUSED = 'paused';

    /** @param array<string, string> $corrections field key => value (check page, for all letters) */
    public function __construct(
        public readonly int $id,
        public readonly int $entryId,
        public readonly int $studentId,
        public string $status = self::OPEN,
        public array $corrections = [],
        public readonly int $created = 0,
        public readonly int $createdBy = 0,
        public int $updated = 0,
        /** "Wiedervorlage": "Y-m-d", '' = none */
        public string $resubmitDate = '',
        public string $resubmitNote = ''
    ) {
    }

    public function resubmitDay(): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->resubmitDate);
        return $d === false ? null : $d;
    }

    /** The follow-up is due (today or earlier). */
    public function resubmitDue(\DateTimeImmutable $today): bool
    {
        $day = $this->resubmitDay();
        return $day !== null && $day <= $today;
    }

    /** Open or paused: the student's current procedure. */
    public function isRunning(): bool
    {
        return $this->status === self::OPEN || $this->status === self::PAUSED;
    }
}
