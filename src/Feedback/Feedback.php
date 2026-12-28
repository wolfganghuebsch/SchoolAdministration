<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/** One message of a teacher to the administration: an idea, a problem or praise. */
final class Feedback
{
    public const KINDS = ['idea', 'problem', 'praise'];

    public const NEW = 'new';
    public const READ = 'read';
    public const PLANNED = 'planned';
    public const DONE = 'done';
    public const DECLINED = 'declined';
    public const STATES = [self::NEW, self::READ, self::PLANNED, self::DONE, self::DECLINED];
    /** Still to decide: the filter "Offen" of the administration. */
    public const OPEN = [self::NEW, self::READ];

    public const MAX_LENGTH = 4000;

    public function __construct(
        public readonly int $id,
        public readonly int $usrId,
        public readonly string $kind,
        public readonly string $page,
        public readonly string $version,
        public readonly string $message,
        public readonly string $state,
        public readonly string $answer,
        public readonly int $created
    ) {
    }

    /** Short title for lists: the first line of the message. */
    public function title(): string
    {
        $line = trim((string) (preg_split('/\R/u', trim($this->message))[0] ?? ''));
        return mb_strimwidth($line, 0, 90, '…');
    }
}
