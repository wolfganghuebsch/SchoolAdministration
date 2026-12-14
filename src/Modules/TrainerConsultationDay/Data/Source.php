<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * A data source of an entry (e.g. the list of one class): an uploaded file
 * or an ILIAS file object (only its ref id is stored). The parsed table is
 * kept, the uploaded file itself is not.
 */
final class Source
{
    public const UPLOAD = 'upload';
    public const REPOSITORY = 'repo';

    /**
     * @param list<string> $header
     * @param array{sheet?: string, delimiter?: string} $options read options of the file
     */
    public function __construct(
        public readonly int $id,
        public readonly int $entryId,
        public readonly string $title,
        public readonly array $header,
        public readonly int $created,
        public readonly int $rowCount = 0,
        public readonly string $origin = self::UPLOAD,
        public readonly int $fileRefId = 0,
        public readonly array $options = [],
        public readonly int $lastRead = 0
    ) {
    }

    public function isRepositoryFile(): bool
    {
        return $this->origin === self::REPOSITORY && $this->fileRefId > 0;
    }
}
