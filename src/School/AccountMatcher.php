<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * Proposes the ILIAS account of a student (user decision 2026-12-17):
 * only among the members of the chosen courses/groups, first by the same
 * e-mail, else by the same first and last name, and only if exactly one
 * member fits and that member is not already linked to another student.
 * A proposal is never used before a class teacher confirms it.
 */
final class AccountMatcher
{
    public const REASON_EMAIL = 'email';
    public const REASON_NAME = 'name';

    /**
     * @param array<int, array{email: string, first: string, last: string}> $students student id => data (only those without a link)
     * @param array<int, array{email: string, first: string, last: string}> $members usr id => data
     * @param list<int> $taken usr ids already linked to (or proposed for) another student
     * @param array<int, int> $rejected student id => usr id rejected with "Kein Konto"
     * @return array<int, array{0: int, 1: string}> student id => [usr id, reason]
     */
    public static function propose(array $students, array $members, array $taken, array $rejected = []): array
    {
        $free = array_diff_key($members, array_flip($taken));
        $result = [];
        foreach ([self::REASON_EMAIL, self::REASON_NAME] as $reason) {
            $candidates = [];
            foreach ($students as $sid => $s) {
                if (isset($result[$sid])) {
                    continue;
                }
                $key = self::key($s, $reason);
                if ($key === '') {
                    continue;
                }
                $hits = [];
                foreach ($free as $uid => $m) {
                    if (self::key($m, $reason) === $key) {
                        $hits[] = $uid;
                    }
                }
                if (count($hits) === 1 && ($rejected[$sid] ?? 0) !== $hits[0]) {
                    $candidates[$sid] = $hits[0];
                }
            }
            // a member wanted by two students is proposed to nobody
            $counts = array_count_values($candidates);
            foreach ($candidates as $sid => $uid) {
                if ($counts[$uid] === 1) {
                    $result[$sid] = [$uid, $reason];
                    unset($free[$uid]);
                }
            }
        }
        return $result;
    }

    /** @param array{email: string, first: string, last: string} $p */
    private static function key(array $p, string $reason): string
    {
        if ($reason === self::REASON_EMAIL) {
            return mb_strtolower(trim($p['email']));
        }
        $first = self::norm($p['first']);
        $last = self::norm($p['last']);
        return $first !== '' && $last !== '' ? $last . '|' . $first : '';
    }

    private static function norm(string $value): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($value)));
    }
}
