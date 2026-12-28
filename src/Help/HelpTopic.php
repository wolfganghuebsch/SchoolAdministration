<?php

declare(strict_types=1);

namespace SchoolAdministration\Help;

/** One page of the help: a topic or a scenario. */
final class HelpTopic
{
    /** @param list<HelpSection> $sections the first one has no title: the introduction */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        /** heading in the list of topics */
        public readonly string $group,
        /** only in the plugin administration */
        public readonly bool $admin,
        /** only while this module is switched on, '' always */
        public readonly string $module,
        public readonly array $sections
    ) {
    }

    /** First sentence(s): the introduction as plain text. */
    public function summary(): string
    {
        return ($this->sections[0] ?? null)?->title === '' ? $this->sections[0]->plain() : '';
    }
}
