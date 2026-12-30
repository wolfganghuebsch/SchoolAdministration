<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Config\Settings;
use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Hub\GroupTab;
use SchoolAdministration\Modules\ClassBook\Gui\OpenedInIlias;

/**
 * The ILIAS groups and courses a teacher can give a to-do to (user message
 * 2026-12-29): every one the teacher can see, also without being a member and
 * without the right to create an exercise there. Offered are the ones opened
 * last and the own classes. The administration can limit this to one place of
 * the repository (General › Areas); the own classes always stay.
 */
final class TodoGroups
{
    public const SETTING_AREA = 'todo_area_ref';
    /** Types the administration can choose */
    public const AREA_TYPES = ['cat', 'fold', 'grp', 'crs'];
    private const RECENT_MAX = 8;

    private readonly GroupLink $links;

    public function __construct(private readonly \ilDBInterface $db, private readonly int $userId)
    {
        $this->links = new GroupLink($db);
    }

    /** Ref id of the place chosen, 0: the whole repository. One that is gone still limits, so nothing opens up by a deletion. */
    public static function area(): int
    {
        return (new Settings())->getInt(self::SETTING_AREA);
    }

    public static function isAlive(int $refId): bool
    {
        return $refId > 0 && in_array(\ilObject::_lookupType($refId, true), self::AREA_TYPES, true) && !\ilObject::_isInTrash($refId);
    }

    /**
     * @param list<int> $path ref ids from the root to the group, the group included
     */
    public static function isInside(int $area, array $path): bool
    {
        return $area === 0 || in_array($area, $path, true);
    }

    /**
     * What the form offers: opened last first, then the other own classes.
     *
     * @return array<int, array{title: string, place: string}> ref id => group
     */
    public function offered(): array
    {
        if (!GroupStaff::isTeacher($this->userId)) {
            return [];
        }
        $own = $this->own();
        $recent = [];
        foreach (array_unique(array_column(OpenedInIlias::of($this->userId, ['grp', 'crs']), 'ref')) as $refId) {
            if (count($recent) < self::RECENT_MAX && $this->mayGive($refId)) {
                $recent[] = $refId;
            }
        }
        $list = [];
        foreach (array_unique([...$recent, ...$own]) as $refId) {
            $list[$refId] = ['title' => $this->title($refId), 'place' => in_array($refId, $own, true) ? '' : self::place($refId)];
        }
        return $list;
    }

    /** Where it lies: several groups may have the same name. */
    private static function place(int $refId): string
    {
        global $DIC;
        $parent = (int) $DIC->repositoryTree()->getParentId($refId);
        return $parent > 0 && $parent !== (int) ROOT_FOLDER_ID ? (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($parent)) : '';
    }

    /** Asked again for every group that is sent. */
    public function mayGive(int $refId): bool
    {
        global $DIC;
        if (!GroupStaff::isTeacher($this->userId) || !GroupStaff::isGroup($refId) || GroupTab::isOwnGroup($refId)
            || !$DIC->access()->checkAccess('visible', '', $refId)) {
            return false;
        }
        $objId = $this->links->objectOf($refId);
        return !($objId > 0 && Demo::isDemo($objId))
            && (in_array($refId, $this->own(), true)
                || self::isInside(self::area(), array_map('intval', $DIC->repositoryTree()->getPathId($refId))));
    }

    /** The name of the class if the plugin is used there, else the title in ILIAS. */
    public function title(int $refId): string
    {
        $objId = $this->links->objectOf($refId);
        $title = $objId > 0 && GroupLink::aliveRef($objId) > 0 ? \ilObjSchoolAdministration::lookupClassTitle($objId) : '';
        return $title !== '' ? $title : (string) \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId));
    }

    /** Class teachers and the school management may change and see all to-dos of a group. */
    public function isLead(int $refId): bool
    {
        return (GroupStaff::of($refId)[$this->userId] ?? false) || $this->isLeadOfClass($refId);
    }

    private function isLeadOfClass(int $refId): bool
    {
        $objId = $this->links->objectOf($refId);
        $classRef = $objId > 0 ? GroupLink::aliveRef($objId) : 0;
        return $classRef > 0 && \SchoolAdministration\School\Staff::isLead($objId, $classRef, $this->userId);
    }

    /** @var list<int>|null */
    private ?array $own = null;

    /** @return list<int> groups and courses of the own classes with the plugin, by title */
    public function own(): array
    {
        if ($this->own !== null) {
            return $this->own;
        }
        $mine = array_map('intval', \ilParticipants::_getMembershipByType($this->userId, ['grp', 'crs']));
        $set = $this->db->query('SELECT l.obj_id, l.grp_ref_id FROM ' . GroupLink::TABLE . ' l JOIN object_reference r ON r.ref_id = l.grp_ref_id AND r.deleted IS NULL'
            . ' WHERE ' . $this->db->in('r.obj_id', $mine, false, 'integer')
            . ' OR EXISTS (SELECT 1 FROM xsa_teacher t WHERE t.obj_id = l.obj_id AND t.usr_id = ' . $this->db->quote($this->userId, 'integer') . ')');
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            if (!Demo::isDemo($objId) && GroupLink::aliveRef($objId) > 0) {
                $list[(int) $row['grp_ref_id']] = \ilObjSchoolAdministration::lookupClassTitle($objId);
            }
        }
        asort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $this->own = array_keys($list);
    }
}
