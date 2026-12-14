<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * A team of teachers who hold their talks together in one room.
 * Teachers are ILIAS users (ids only); names, login and e-mail are always
 * read live from ILIAS.
 */
final class Team
{
    /**
     * @param list<int> $userIds teachers (ILIAS user ids)
     */
    public function __construct(
        public readonly int $id,
        public readonly int $entryId,
        /** Optional own name; '' means "Team <n>". */
        public string $name,
        /** Teachers without an ILIAS account, plain names, one per line (also the free text before 0.9.0). */
        public string $legacyTeachers = '',
        public string $room = '',
        public array $userIds = [],
        public int $sorting = 0,
        /** Ref id of the team's native booking pool, 0 if none. */
        public int $poolRefId = 0,
        /** Booking object of the team in the pool of the entry (Set up booking), 0 = none. */
        public int $bookObjId = 0,
        /** @var list<string> classes the team is responsible for; [] = all (letters show it to everyone) */
        public array $classes = []
    ) {
    }

    /** @return list<string> teachers without an ILIAS account (plain names) */
    public function plainNames(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R|,/u', $this->legacyTeachers) ?: []), 'strlen'));
    }

    /**
     * Natural order by name ("Team 2" before "Team 10"); teams without a
     * name last, in the order they were created.
     *
     * @param list<Team> $teams
     * @return list<Team>
     */
    public static function sortByName(array $teams): array
    {
        usort($teams, static function (Team $a, Team $b): int {
            $an = trim($a->name);
            $bn = trim($b->name);
            if (($an === '') !== ($bn === '')) {
                return $an === '' ? 1 : -1;
            }
            return strnatcasecmp($an, $bn) ?: $a->id <=> $b->id;
        });
        return $teams;
    }

    /** Short label without the teachers: its own name, else "Team <n>". */
    public static function shortLabel(string $teamWord, int $number, string $name): string
    {
        return trim($name) !== '' ? trim($name) : $teamWord . ' ' . $number;
    }

    /**
     * Label of a team: its own name, else "Team <n>: <teachers>".
     *
     * @param list<string> $teachers
     */
    public static function label(string $teamWord, int $number, string $name, array $teachers): string
    {
        if (trim($name) !== '') {
            return trim($name);
        }
        $label = $teamWord . ' ' . $number;
        $teachers = array_values(array_filter(array_map('trim', $teachers), 'strlen'));
        return $teachers === [] ? $label : $label . ': ' . implode(', ', $teachers);
    }

    /**
     * New sorting after moving one team up (-1) or down (+1).
     *
     * @param list<int> $ids team ids in their current order
     * @return list<int> team ids in the new order
     */
    public static function move(array $ids, int $id, int $direction): array
    {
        $pos = array_search($id, $ids, true);
        $target = $pos === false ? false : $pos + $direction;
        if ($target === false || $target < 0 || $target >= count($ids)) {
            return $ids;
        }
        [$ids[$pos], $ids[$target]] = [$ids[$target], $ids[$pos]];
        return $ids;
    }
}
