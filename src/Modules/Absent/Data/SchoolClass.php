<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/** Class data of an Absentismus entry (the class name is the entry title). */
final class SchoolClass
{
    /**
     * @param list<string> $header columns of the last upload
     */
    public function __construct(
        public readonly int $entryId,
        public int $formId = 0,
        public string $teacherName = '',
        public string $teacherInitials = '',
        public int $createdBy = 0,
        public int $lastActivity = 0,
        public array $header = []
    ) {
    }
}
