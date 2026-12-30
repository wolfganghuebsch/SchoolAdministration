<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

use SchoolAdministration\Hub\LearningPages;

/**
 * What the plugin LearningPageAssistant says about its AI connection, and what
 * the help chat still lacks (user message 2026-12-29: one switch for both).
 * Its answer is checked here; an older version cannot say more than "ready".
 */
final class AiState
{
    public const PLUGIN = 'plugin';
    public const CONTRACT = 'contract';
    public const SWITCH = 'switch';
    public const CONNECTION = 'connection';
    public const RELEASE = 'release';
    /** the approval of the school for this AI service, given there (since 1.10.224) */
    public const APPROVAL = 'approval';
    public const UPDATE = 'update';
    /** the version there does not say which of the two it is */
    public const UPDATE_OR_APPROVAL = 'update_approval';

    private function __construct(
        public readonly bool $there,
        /** false: an older version, its connection is shared only on its own page */
        public readonly bool $known,
        public readonly bool $released,
        public readonly bool $connected,
        public readonly bool $ready,
        /** null: that version does not say */
        public readonly ?bool $approved
    ) {
    }

    public static function read(): self
    {
        return self::from(LearningPages::call('isAiReady'), LearningPages::call('getAiState'));
    }

    public static function from(mixed $ready, mixed $state): self
    {
        $known = is_array($state) && is_bool($state['released'] ?? null) && is_bool($state['connection'] ?? null);
        return new self(
            $ready !== null,
            $known,
            $known ? $state['released'] : $ready === true,
            $known ? $state['connection'] : $ready === true,
            $ready === true,
            $known && is_bool($state['approved'] ?? null) ? $state['approved'] : null
        );
    }

    /**
     * The switch as it is shown: never on while the connection is not shared,
     * so an update opens nothing and switching on stays a deliberate step.
     */
    public function shownOn(bool $on): bool
    {
        return $on && ($this->released || !$this->known);
    }

    /** @return list<string> what is missing, in the order in which it is done; empty: the chat runs */
    public function missing(bool $contract, bool $on): array
    {
        if (!$this->there) {
            return [self::PLUGIN];
        }
        $missing = [];
        if ($this->known && !$this->connected) {
            $missing[] = self::CONNECTION;
        }
        if ($this->approved === false) {
            $missing[] = self::APPROVAL;
        }
        if (!$contract) {
            $missing[] = self::CONTRACT;
        }
        if (!$this->shownOn($on)) {
            $missing[] = self::SWITCH;
        }
        if (!$this->known && !$this->ready) {
            $missing[] = self::RELEASE;
        }
        if ($missing === [] && !$this->ready) {
            return [$this->approved === null ? self::UPDATE_OR_APPROVAL : self::UPDATE];
        }
        return $missing;
    }

    /** Shares the connection or takes that back; true if it is so now. An older version is left alone. */
    public function share(bool $on): bool
    {
        return !$this->known || $this->released === $on || LearningPages::call('allowAi', [$on]) === true;
    }
}
