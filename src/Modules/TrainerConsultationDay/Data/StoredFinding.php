<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Check\Severity;

/** A saved finding with its state (open, corrected, ignored). */
final class StoredFinding
{
    public const OPEN = 'open';
    public const FIXED = 'fixed';
    public const IGNORED = 'ignored';

    public function __construct(
        public readonly int $id,
        public readonly int $sourceId,
        public readonly int $line,
        public readonly string $column,
        public readonly string $rule,
        public readonly Severity $severity,
        public readonly string $original,
        public readonly ?string $suggestion,
        public readonly string $state,
        public readonly ?string $corrected,
        public readonly int $changedBy,
        public readonly int $changedAt
    ) {
    }

    public function isOpen(): bool
    {
        return $this->state === self::OPEN;
    }
}
