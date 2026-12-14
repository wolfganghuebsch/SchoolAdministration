<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Gui;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;

/**
 * Texts of a team for all views. Teacher names are always read live
 * from ILIAS (only user ids are stored) and shown as "Firstname Lastname".
 */
final class TeamText
{
    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    /** Own name, else "Team <n>" – where the teachers are shown next to it. */
    public function shortLabel(Team $team, int $number): string
    {
        return Team::shortLabel($this->plugin->txt('tcd_team_word'), $number, $team->name);
    }

    /** Own name, else "Team <n>: <teachers>". */
    public function label(Team $team, int $number): string
    {
        return Team::label($this->plugin->txt('tcd_team_word'), $number, $team->name, self::names($team));
    }

    /** Booking person (not a teacher): "Lastname, Firstname (login)". */
    public function user(int $userId): string
    {
        $name = \ilObjUser::_lookupName($userId);
        if (($name['login'] ?? '') === '') {
            return $this->plugin->txt('tcd_team_user_deleted');
        }
        return trim($name['lastname'] . ', ' . $name['firstname'], ', ') . ' (' . $name['login'] . ')';
    }

    /** "Firstname Lastname" of an ILIAS user; deleted user: a hint. */
    public function name(int $userId): string
    {
        $name = self::fullName($userId);
        return $name !== '' ? $name : $this->plugin->txt('tcd_team_user_deleted');
    }

    /**
     * Teachers of the team for all views: "Firstname Lastname" of the
     * ILIAS users, plain names as entered (deleted users: a hint).
     *
     * @return list<string>
     */
    public function teachers(Team $team): array
    {
        return [...array_map(fn(int $id) => $this->name($id), $team->userIds), ...$team->plainNames()];
    }

    /**
     * Teachers of the team without hints (letters, short lines):
     * "Firstname Lastname" of the ILIAS users, plain names as entered.
     *
     * @return list<string>
     */
    public static function names(Team $team): array
    {
        $names = array_map(static fn(int $id) => self::fullName($id), $team->userIds);
        return array_values(array_filter(array_map('trim', [...$names, ...$team->plainNames()]), 'strlen'));
    }

    /** "Firstname Lastname" (login if both are empty); '' for a deleted user. */
    public static function fullName(int $userId): string
    {
        $name = \ilObjUser::_lookupName($userId);
        if (($name['login'] ?? '') === '') {
            return '';
        }
        return self::join((string) ($name['firstname'] ?? ''), (string) ($name['lastname'] ?? ''), (string) $name['login']);
    }

    /** "Firstname Lastname"; the login only if both names are empty. */
    public static function join(string $firstname, string $lastname, string $login): string
    {
        $full = trim(trim($firstname) . ' ' . trim($lastname));
        return $full !== '' ? $full : trim($login);
    }

    public static function legacy(Team $team): string
    {
        return implode(', ', array_filter(array_map('trim', preg_split('/\R/', trim($team->legacyTeachers)) ?: []), 'strlen'));
    }

    /**
     * Teams with their number (1, 2, ...) in their order.
     *
     * @param list<Team> $teams
     * @return array<int, Team> number => team
     */
    public static function numbered(array $teams): array
    {
        $result = [];
        foreach (array_values($teams) as $index => $team) {
            $result[$index + 1] = $team;
        }
        return $result;
    }
}
