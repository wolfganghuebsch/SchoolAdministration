<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/** One conference of a class (table xsa_pr_entry): dates and the subjects of the class in their order. */
final class PrEntry
{
    /** @param list<string> $subjects */
    public function __construct(
        public readonly int $entryId,
        public ?string $conferenceDate = null,
        public string $letterDate = '',
        public array $subjects = [],
        public int $createdBy = 0,
        public int $sentAt = 0,
        public int $lastChange = 0,
        /** The class teacher who signs the letters (chosen if there are several) */
        public int $signerId = 0
    ) {
    }

    /** Set up once the conference date is there. */
    public function isSetUp(): bool
    {
        return $this->conferenceDate !== null && $this->subjects !== [];
    }

    /**
     * Subjects from lines: trimmed, empty and repeated ones left out (case
     * does not matter), at most 100 characters.
     *
     * @return list<string>
     */
    public static function parseSubjects(string $text): array
    {
        $subjects = [];
        $seen = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $subject = mb_substr(trim($line), 0, 100);
            $key = mb_strtolower($subject);
            if ($subject !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $subjects[] = $subject;
            }
        }
        return $subjects;
    }
}
