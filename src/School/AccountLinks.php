<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * The ILIAS accounts of the students of an object (Schüler*innen ›
 * ILIAS-Konten, user decision 2026-12-17). The plugin proposes an account
 * among the members of the chosen courses/groups (AccountMatcher); only a
 * CONFIRMED link is used (mails, "Meine Abgaben"). Every change is logged.
 * The daily cron job (Cron\AccountLinkJob) tells the class teachers about
 * new proposals and accounts that left the course.
 */
final class AccountLinks
{
    public const PROPOSED = 'proposed';
    public const CONFIRMED = 'confirmed';
    public const NONE = 'none';

    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    // ---------------------------------------------------------------------
    // Courses and groups searched
    // ---------------------------------------------------------------------

    /** @return list<int> ref ids */
    public function sources(): array
    {
        $set = $this->db->queryF('SELECT ref_id FROM xsa_acc_source WHERE obj_id = %s', ['integer'], [$this->objId]);
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['ref_id'];
        }
        return $ids;
    }

    /** @param list<int> $refIds */
    public function setSources(array $refIds): void
    {
        $this->db->manipulateF('DELETE FROM xsa_acc_source WHERE obj_id = %s', ['integer'], [$this->objId]);
        foreach (array_unique(array_map('intval', $refIds)) as $refId) {
            if ($refId > 0) {
                $this->db->insert('xsa_acc_source', ['obj_id' => ['integer', $this->objId], 'ref_id' => ['integer', $refId]]);
            }
        }
    }

    /** "grp" | "crs" | "mixed": what the students are members of (nothing chosen: "grp"). */
    public function sourceType(): string
    {
        $types = array_values(array_unique(array_map(static fn(int $ref): string => \ilObject::_lookupType($ref, true), $this->sources())));
        return match ($types) {
            [], ['grp'] => 'grp',
            ['crs'] => 'crs',
            default => 'mixed',
        };
    }

    /** @return list<int> usr ids of the members (not tutors or admins) of the chosen courses/groups that still exist */
    public function members(): array
    {
        $ids = [];
        foreach ($this->sources() as $refId) {
            if (!\ilObject::_exists($refId, true) || \ilObject::_isInTrash($refId)) {
                continue;
            }
            foreach (\ilParticipants::getInstance($refId)->getMembers() as $usrId) {
                $ids[(int) $usrId] = true;
            }
        }
        return array_keys($ids);
    }

    // ---------------------------------------------------------------------
    // Links
    // ---------------------------------------------------------------------

    /** @return array<int, array{usr_id: int, state: string, reason: string, changed: int, changed_by: int}> student id => link */
    public function all(): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_acc_link WHERE obj_id = %s', ['integer'], [$this->objId]);
        $links = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $links[(int) $row['student_id']] = [
                'usr_id' => (int) $row['usr_id'],
                'state' => (string) $row['state'],
                'reason' => (string) $row['reason'],
                'changed' => (int) $row['changed'],
                'changed_by' => (int) $row['changed_by'],
            ];
        }
        return $links;
    }

    /** @return array<int, int> student id => usr id, only confirmed links of accounts that still exist */
    public function confirmed(): array
    {
        $result = [];
        foreach ($this->all() as $sid => $link) {
            if ($link['state'] === self::CONFIRMED && \ilObjUser::_lookupLogin($link['usr_id']) !== '') {
                $result[$sid] = $link['usr_id'];
            }
        }
        return $result;
    }

    public function confirm(int $studentId, int $usrId, string $reason, int $by): void
    {
        $this->set($studentId, $usrId, self::CONFIRMED, $reason, $by);
        $this->log($studentId, $usrId, 'confirm', $by);
    }

    /** "Kein Konto": the rejected proposal ($usrId) is not proposed again. */
    public function none(int $studentId, int $usrId, int $by): void
    {
        $this->set($studentId, $usrId, self::NONE, '', $by);
        $this->log($studentId, 0, 'none', $by);
    }

    /** "Zuordnung aufheben": the student is searched again. */
    public function unlink(int $studentId, int $by): void
    {
        $old = $this->all()[$studentId] ?? null;
        $this->db->manipulateF('DELETE FROM xsa_acc_link WHERE obj_id = %s AND student_id = %s', ['integer', 'integer'], [$this->objId, $studentId]);
        $this->log($studentId, $old['usr_id'] ?? 0, 'unlink', $by);
    }

    /**
     * Searches the members anew: proposals are made again for every
     * student without a confirmed link (archived students are left out).
     *
     * @param list<Student> $students active students
     * @return int number of open proposals
     */
    public function sync(array $students, array $map): int
    {
        $links = $this->all();
        // old proposals are made anew (a member may have gone or become ambiguous)
        $this->db->manipulateF('DELETE FROM xsa_acc_link WHERE obj_id = %s AND state = %s', ['integer', 'text'], [$this->objId, self::PROPOSED]);
        $taken = [];
        $rejected = [];
        foreach ($links as $sid => $link) {
            if ($link['state'] === self::CONFIRMED) {
                $taken[] = $link['usr_id'];
            } elseif ($link['state'] === self::NONE) {
                $rejected[$sid] = $link['usr_id'];
            }
        }
        $open = [];
        foreach ($students as $s) {
            $state = $links[$s->id]['state'] ?? '';
            if ($state !== self::CONFIRMED) {
                $open[$s->id] = [
                    'email' => Record::value($s->row, $map, 'email'),
                    'first' => $s->firstName(),
                    'last' => $s->lastName(),
                ];
            }
        }
        $members = [];
        foreach ($this->members() as $usrId) {
            $name = \ilObjUser::_lookupName($usrId);
            $members[$usrId] = [
                'email' => (string) \ilObjUser::_lookupEmail($usrId),
                'first' => (string) ($name['firstname'] ?? ''),
                'last' => (string) ($name['lastname'] ?? ''),
            ];
        }
        $proposals = AccountMatcher::propose($open, $members, $taken, $rejected);
        foreach ($proposals as $sid => [$usrId, $reason]) {
            // a "Kein Konto" with a new, different candidate becomes a proposal again
            $this->set($sid, $usrId, self::PROPOSED, $reason, 0);
        }
        return count($proposals);
    }

    /** Values of memberState(): in the group, found there but not confirmed yet, not found. */
    public const MEMBER = 'yes';
    public const MEMBER_CONFIRM = 'confirm';
    public const MEMBER_NOT = 'no';

    /**
     * Column "Gruppenmitglied" of the students (call sync() before, proposals may be old).
     *
     * @param array{usr_id: int, state: string}|null $link link of the student, see all()
     * @param array<int, mixed> $members usr id => anything, the members of the courses/groups
     */
    public static function memberState(?array $link, array $members): string
    {
        if ($link === null || !isset($members[$link['usr_id']])) {
            return self::MEMBER_NOT;
        }
        return match ($link['state']) {
            self::CONFIRMED => self::MEMBER,
            self::PROPOSED => self::MEMBER_CONFIRM,
            default => self::MEMBER_NOT,
        };
    }

    /**
     * What a class teacher should check: proposals and confirmed accounts no
     * longer in the courses/groups (or deleted).
     *
     * @return list<string> keys "p:<student>:<usr>" / "g:<student>:<usr>"
     */
    public function openKeys(): array
    {
        $members = array_flip($this->members());
        $keys = [];
        foreach ($this->all() as $sid => $link) {
            if ($link['state'] === self::PROPOSED) {
                $keys[] = 'p:' . $sid . ':' . $link['usr_id'];
            } elseif ($link['state'] === self::CONFIRMED && (!isset($members[$link['usr_id']]) || \ilObjUser::_lookupLogin($link['usr_id']) === '')) {
                $keys[] = 'g:' . $sid . ':' . $link['usr_id'];
            }
        }
        return $keys;
    }

    /** @return list<string> keys the class teachers were told about */
    public function notified(): array
    {
        $set = $this->db->queryF('SELECT notified FROM xsa_acc_notice WHERE obj_id = %s', ['integer'], [$this->objId]);
        $row = $this->db->fetchAssoc($set);
        $list = $row ? json_decode((string) $row['notified'], true) : [];
        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /** @param list<string> $keys */
    public function setNotified(array $keys): void
    {
        $this->db->replace('xsa_acc_notice', ['obj_id' => ['integer', $this->objId]], ['notified' => ['clob', json_encode(array_values($keys), JSON_THROW_ON_ERROR)]]);
    }

    /** @return list<int> obj ids with at least one course/group (cron job) */
    public static function objectsWithSources(\ilDBInterface $db): array
    {
        $set = $db->query('SELECT DISTINCT obj_id FROM xsa_acc_source');
        $ids = [];
        while ($row = $db->fetchAssoc($set)) {
            $ids[] = (int) $row['obj_id'];
        }
        return $ids;
    }

    public function deleteAll(): void
    {
        foreach (['xsa_acc_source', 'xsa_acc_link', 'xsa_acc_log', 'xsa_acc_notice'] as $table) {
            $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE obj_id = %s', ['integer'], [$this->objId]);
        }
    }

    private function set(int $studentId, int $usrId, string $state, string $reason, int $by): void
    {
        $this->db->replace(
            'xsa_acc_link',
            ['obj_id' => ['integer', $this->objId], 'student_id' => ['integer', $studentId]],
            [
                'usr_id' => ['integer', $usrId],
                'state' => ['text', $state],
                'reason' => ['text', $reason],
                'changed' => ['integer', time()],
                'changed_by' => ['integer', $by],
            ]
        );
    }

    private function log(int $studentId, int $usrId, string $action, int $by): void
    {
        $this->db->insert('xsa_acc_log', [
            'id' => ['integer', $this->db->nextId('xsa_acc_log')],
            'obj_id' => ['integer', $this->objId],
            'student_id' => ['integer', $studentId],
            'usr_id' => ['integer', $usrId],
            'action' => ['text', $action],
            'done_by' => ['integer', $by],
            'done_at' => ['integer', time()],
        ]);
    }
}
