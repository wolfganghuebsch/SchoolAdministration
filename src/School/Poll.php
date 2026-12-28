<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * A poll of tab "Lehrkräfte" › "Umfragen" (user decision 2026-12-17): a
 * question with answers, one or several may be chosen, open until
 * "Abstimmen bis" (that day included), for the chosen teachers of the
 * Kollegium ($voters, null: all). Not anonymous.
 */
final class Poll
{
    /**
     * @param list<array{id: int, title: string}> $options
     */
    public function __construct(
        public readonly int $id,
        public readonly int $objId,
        public readonly string $question,
        public readonly array $options,
        public readonly bool $multi,
        public readonly ?string $deadline,
        public readonly int $remindDays,
        public readonly int $reminded,
        public readonly ?int $deleteDays,
        public readonly int $createdBy,
        public readonly int $created,
        public readonly int $sent,
        public readonly ?array $voters = null
    ) {
    }

    /**
     * Who is asked: the chosen teachers who are still in the Kollegium
     * (a poll without a choice: the whole Kollegium).
     *
     * @param list<int> $kollegium
     * @return list<int>
     */
    public function participants(array $kollegium): array
    {
        return $this->voters === null ? $kollegium : array_values(array_intersect($kollegium, $this->voters));
    }

    /** Votes are taken until the end of the deadline day. */
    public function isOpen(string $today): bool
    {
        return $this->deadline === null || $today <= $this->deadline;
    }

    /** The automatic reminder is due (once, X days before the deadline, invitation sent). */
    public function reminderDue(string $today): bool
    {
        if ($this->sent === 0 || $this->remindDays <= 0 || $this->reminded > 0 || $this->deadline === null || !$this->isOpen($today)) {
            return false;
        }
        $from = (new \DateTimeImmutable($this->deadline))->modify('-' . $this->remindDays . ' days')->format('Y-m-d');
        return $today >= $from;
    }

    /** Deleted automatically: the given number of days after the deadline (empty: never). */
    public function deletionDue(string $today): bool
    {
        if ($this->deleteDays === null || $this->deadline === null) {
            return false;
        }
        return $today > (new \DateTimeImmutable($this->deadline))->modify('+' . $this->deleteDays . ' days')->format('Y-m-d');
    }

    /**
     * New answers from the lines of the form: an answer with the same text
     * keeps its id (its votes stay), a new one gets a new id.
     *
     * @param list<array{id: int, title: string}> $old
     * @param list<string> $titles
     * @return list<array{id: int, title: string}>
     */
    public static function mergeOptions(array $old, array $titles): array
    {
        $byTitle = [];
        $next = 1;
        foreach ($old as $o) {
            $byTitle[$o['title']] ??= $o['id'];
            $next = max($next, $o['id'] + 1);
        }
        $result = [];
        $used = [];
        foreach ($titles as $title) {
            $title = trim($title);
            if ($title === '' || isset($used[$title])) {
                continue;
            }
            $used[$title] = true;
            $result[] = ['id' => $byTitle[$title] ?? $next++, 'title' => $title];
        }
        return $result;
    }

    /**
     * Votes per answer.
     *
     * @param array<int, array{choices: list<int>, comment: string, changed: int}> $answers usr id => answer
     * @return array<int, list<int>> option id => user ids
     */
    public function tally(array $answers): array
    {
        $result = [];
        foreach ($this->options as $o) {
            $result[$o['id']] = [];
        }
        foreach ($answers as $usrId => $a) {
            foreach ($a['choices'] as $choice) {
                if (isset($result[$choice])) {
                    $result[$choice][] = (int) $usrId;
                }
            }
        }
        return $result;
    }
}
