<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;

/**
 * The open class matters of a student account ("Klassengeschäfte (n)" in
 * the main bar, user decision 2026-12-17): announced, not ticked, for a
 * CONFIRMED link of the account to an active student, until 14 days after
 * "Abgeben bis" (then still open, but no longer shown).
 */
final class OpenItems
{
    /** Days after "Abgeben bis" an open class matter is still shown (marked overdue). */
    public const OVERDUE_DAYS = 14;

    /** @var array<int, list<array{entry_id: int, obj_id: int, title: string, deadline: ?string, file_rid: string, missing: list<string>}>> per request */
    private static array $cache = [];

    /**
     * "missing": the columns still open (empty if the Klassengeschäft has
     * only one; then the title says it all). Texts entered never show.
     *
     * @return list<array{entry_id: int, obj_id: int, title: string, deadline: ?string, file_rid: string, missing: list<string>}> sorted by deadline
     */
    public static function forUser(\ilDBInterface $db, int $usrId): array
    {
        if (isset(self::$cache[$usrId])) {
            return self::$cache[$usrId];
        }
        if ($usrId <= 0 || $usrId === ANONYMOUS_USER_ID || !ModuleRegistry::isEnabled(SubmissionsModule::ID)
            || !$db->tableExists('xsa_sbm') || !$db->tableExists('xsa_acc_link')) {
            return self::$cache[$usrId] = [];
        }
        $from = (new \DateTimeImmutable('today'))->modify('-' . self::OVERDUE_DAYS . ' days')->format('Y-m-d');
        $set = $db->queryF(
            'SELECT e.id entry_id, e.obj_id, e.title, s.deadline, s.file_rid, l.student_id'
            . ' FROM xsa_acc_link l'
            . ' JOIN xsa_school_student st ON st.id = l.student_id AND st.archived = 0'
            . ' JOIN xsa_entry e ON e.obj_id = l.obj_id AND e.module = %s AND e.is_online = 1'
            . ' JOIN xsa_sbm s ON s.entry_id = e.id AND s.sent > 0 AND (s.deadline IS NULL OR s.deadline >= %s)'
            . ' WHERE l.usr_id = %s AND l.state = %s'
            . ' ORDER BY s.deadline, e.title',
            ['text', 'date', 'integer', 'text'],
            [SubmissionsModule::ID, $from, $usrId, 'confirmed']
        );
        $items = [];
        $alive = [];
        $repo = new SubmissionRepository($db);
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            $alive[$objId] ??= \ilObject::_hasUntrashedReference($objId);
            if (!$alive[$objId]) {
                continue;
            }
            $entryId = (int) $row['entry_id'];
            $columns = $repo->columns($entryId);
            $missing = Column::missing($columns, $repo->ticks($entryId), $repo->notes($entryId), (int) $row['student_id']);
            if ($missing === []) {
                continue;
            }
            $items[] = [
                'entry_id' => (int) $row['entry_id'],
                'obj_id' => $objId,
                'title' => (string) $row['title'],
                'deadline' => $row['deadline'] !== null && $row['deadline'] !== '' ? substr((string) $row['deadline'], 0, 10) : null,
                'file_rid' => (string) ($row['file_rid'] ?? ''),
                'missing' => count(array_filter($columns, static fn(Column $c): bool => $c->reminds())) > 1 ? array_map(static fn(Column $c): string => $c->title, $missing) : [],
            ];
        }
        return self::$cache[$usrId] = $items;
    }
}
