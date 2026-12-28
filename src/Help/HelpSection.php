<?php

declare(strict_types=1);

namespace SchoolAdministration\Help;

/** One heading of a topic (or one step of a scenario) with its text. */
final class HelpSection
{
    /**
     * @param list<string>                                                                       $keys   pages this section explains
     * @param list<array{type: string, text?: string, items?: list<string>, file?: string}> $blocks see HelpBook
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $keys,
        public readonly array $blocks
    ) {
    }

    /** Text without marks, for the search. */
    public function plain(): string
    {
        $parts = [];
        foreach ($this->blocks as $block) {
            if ($block['type'] !== 'image') {
                $parts[] = $block['text'] ?? implode(' ', $block['items'] ?? []);
            }
        }
        return str_replace('**', '', implode(' ', $parts));
    }
}
