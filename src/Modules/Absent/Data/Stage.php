<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/** One stage of a school form's list for minors or adults (e.g. "1. Mahnung"). */
final class Stage
{
    public const MINOR = 'minor';
    public const ADULT = 'adult';
    public const GROUPS = [self::MINOR, self::ADULT];

    /** Salutation of the step's letters: the teacher chooses, or always "Familie" (minors only) / always neutral. */
    public const SAL_CHOOSE = 'choose';
    public const SAL_FAMILY = 'family';
    public const SAL_NEUTRAL = 'neutral';
    public const SALUTATIONS = [self::SAL_CHOOSE, self::SAL_FAMILY, self::SAL_NEUTRAL];

    /** Kind of step: a letter (Word template), a contact person is brought in, a talk, or an own step of the school. */
    public const KIND_LETTER = 'letter';
    public const KIND_CONTACT = 'contact';
    public const KIND_TALK = 'talk';
    public const KIND_CUSTOM = 'custom';
    public const KINDS = [self::KIND_LETTER, self::KIND_CONTACT, self::KIND_TALK, self::KIND_CUSTOM];

    /**
     * @param int $templateId letter template of the module, 0 = module default
     * @param int $nextDays   days after "sent" until "next stage?", 0 = module default
     */
    public function __construct(
        public readonly int $id,
        public readonly int $formId,
        public readonly string $group,
        public readonly int $position,
        public readonly string $title,
        public readonly int $templateId = 0,
        public readonly int $nextDays = 0,
        public readonly string $salutation = self::SAL_CHOOSE,
        public readonly string $kind = self::KIND_LETTER,
        // contact step: function of the person (e.g. "Schulsozialarbeit"), '' = the teacher chooses any
        public readonly string $contactFunction = ''
    ) {
    }

    public function isLetter(): bool
    {
        return $this->kind === self::KIND_LETTER;
    }

    public function withTemplate(int $templateId): self
    {
        return new self($this->id, $this->formId, $this->group, $this->position, $this->title, $templateId, $this->nextDays, $this->salutation, $this->kind, $this->contactFunction);
    }

    /** The fixed salutation of the letters, null if the teacher chooses ("family" only for minors). */
    public function fixedSalutation(): ?string
    {
        return match (true) {
            $this->salutation === self::SAL_NEUTRAL => 'neutral',
            $this->salutation === self::SAL_FAMILY && $this->group === self::MINOR => 'family',
            default => null,
        };
    }
}
