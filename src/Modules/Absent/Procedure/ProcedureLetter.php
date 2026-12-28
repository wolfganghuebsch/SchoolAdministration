<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/**
 * An entry of a procedure for one procedure step: a letter (draft, sent,
 * cancelled) or another kind of step (contact person, talk, own step),
 * recorded as done ("sent") on its date.
 */
final class ProcedureLetter
{
    public const DRAFT = 'draft';
    public const SENT = 'sent';
    public const CANCELLED = 'cancelled';

    /** "family" only for minors: both parents, "Familie <Name>" */
    public const SALUTATIONS = ['neutral', 'female', 'male', 'family'];
    /** What the teacher may choose when the step has no fixed salutation. */
    public const CHOICES = ['neutral', 'female', 'male'];
    /** A short dated note in a procedure (e.g. a phone call); not a step of the school form. */
    public const KIND_NOTE = 'note';

    /** @param array<string, string> $corrections field key => value, for this letter only (dates, absences) */
    public function __construct(
        public readonly int $id,
        public readonly int $caseId,
        public int $stageId,
        public string $group,
        public int $position,
        public string $stageTitle,
        public string $status = self::DRAFT,
        public string $letterDate = '',
        public string $sentDate = '',
        public string $absences = '',
        public string $partial = '',
        public string $recipient = 'auto',
        public string $salutation = 'neutral',
        public array $corrections = [],
        public readonly int $created = 0,
        public readonly int $createdBy = 0,
        public string $kind = 'letter',
        public string $note = '',
        public string $participants = '',
        public int $personId = 0,
        /** "H:i" for steps and notes; '' for letters (a letter has only a date) */
        public string $time = ''
    ) {
    }

    public function isNote(): bool
    {
        return $this->kind === self::KIND_NOTE;
    }

    public function isLetter(): bool
    {
        return $this->kind === 'letter';
    }

    public function letterDay(): \DateTimeImmutable
    {
        return self::day($this->letterDate) ?? new \DateTimeImmutable('today');
    }

    /** Date and time of a step or note ("15.12.2026 14:30"), only the date for letters. */
    public function when(): string
    {
        return $this->letterDay()->format('d.m.Y') . ($this->time !== '' ? ' ' . $this->time : '');
    }

    /**
     * The last step of a procedure by date and time (not by when it was
     * entered): notes and cancelled letters are no steps.
     *
     * @param list<ProcedureLetter> $entries oldest entered first
     */
    public static function lastStep(array $entries): ?self
    {
        $last = null;
        foreach ($entries as $e) {
            if ($e->status !== self::CANCELLED && !$e->isNote() && ($last === null || $e->sortKey() >= $last->sortKey())) {
                $last = $e;
            }
        }
        return $last;
    }

    /** Sort key: date and time. */
    public function sortKey(): string
    {
        return $this->letterDate . ' ' . ($this->time !== '' ? $this->time : '00:00');
    }

    public function sentDay(): ?\DateTimeImmutable
    {
        return self::day($this->sentDate);
    }

    private static function day(string $value): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d === false ? null : $d;
    }
}
