<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

/** A piece of the help the chat may answer from. */
final class Passage
{
    /** @param string $source name of the book, e.g. "Schulias-Hilfe" or the title of the ILIAS manual */
    public function __construct(
        public readonly string $source,
        public readonly string $title,
        public readonly string $text,
        public readonly string $url
    ) {
    }

    public function label(): string
    {
        return $this->source . ' › ' . $this->title;
    }
}
