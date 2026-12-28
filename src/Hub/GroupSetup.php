<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Demo\DemoContent;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\Staff;

/**
 * Sets Class up for a group or course: a new object in the folder of
 * the administration (General › Areas). It belongs to its group for good;
 * only the administration assigns existing objects (user decision 2026-12-26).
 * The permissions of the group itself are never changed.
 */
final class GroupSetup
{
    /** Category that holds the objects made from a group. */
    public const SETTING_FOLDER = 'class_folder_ref';
    private const OPERATIONS = ['visible', 'read', 'write'];

    public function __construct(private readonly \ILIAS\DI\Container $dic)
    {
    }

    /** Ref id of the folder, 0: none chosen or gone. */
    public function folder(): int
    {
        $refId = (new Settings())->getInt(self::SETTING_FOLDER);
        return $refId > 0 && (new ContainerCatalog($this->dic->database()))->isCategory($refId) ? $refId : 0;
    }

    /** Language key of what stops the person from making a new object, null: nothing. */
    public function problem(int $userId): ?string
    {
        $folder = $this->folder();
        if ($folder === 0) {
            return 'grp_no_folder';
        }
        // with the folders above it, else nobody could open the new object
        return $this->dic->access()->checkAccessOfUser($userId, 'read', '', $folder) ? null : 'grp_folder_no_read';
    }

    /**
     * The object of the group, made now if there is none yet. Two visits at
     * the same moment (double click, two class teachers) make only one.
     *
     * @return int ref id of the object
     */
    public function open(int $groupRefId): int
    {
        $db = $this->dic->database();
        $lock = $db->quote('xsa_group_' . CLIENT_ID . '_' . $groupRefId, 'text');
        $db->query('SELECT GET_LOCK(' . $lock . ', 10)');
        try {
            $objId = $this->links()->objectOf($groupRefId);
            return $objId > 0 ? GroupLink::aliveRef($objId) : $this->create($groupRefId, $this->onlyTrack());
        } finally {
            $db->query('SELECT RELEASE_LOCK(' . $lock . ')');
        }
    }

    /** The education programme if the school has only one; else it is chosen later in the settings (hint in "Übersicht"). */
    private function onlyTrack(): int
    {
        $tracks = (new SchoolFormRepository($this->dic->database()))->all();
        return count($tracks) === 1 ? (int) array_key_first($tracks) : 0;
    }

    /** @return int ref id of the new object */
    private function create(int $groupRefId, int $schoolFormId): int
    {
        $object = new \ilObjSchoolAdministration();
        $object->setTitle(\ilObject::_lookupTitle(\ilObject::_lookupObjId($groupRefId)));
        $object->setOnline(true);
        $object->setSchoolFormId($schoolFormId);
        $object->create();
        $object->createReference();
        $object->putInTree($this->folder());
        $object->setPermissions($this->folder());
        $refId = (int) $object->getRefId();
        $objId = (int) $object->getId();
        // linked first: from now on only the people of the group get in
        $this->links()->link($objId, $groupRefId);
        $staff = $this->staffRoles();
        foreach (array_keys($this->dic->rbac()->review()->getParentRoleIds($refId)) as $roleId) {
            if ((int) $roleId !== (int) SYSTEM_ROLE_ID) {
                $this->dic->rbac()->admin()->revokePermission($refId, (int) $roleId);
            }
        }
        $this->grant($refId, $staff, []);
        // its members are proposed as ILIAS accounts, confirmed by hand as always
        (new AccountLinks($this->dic->database(), $objId))->setSources([$groupRefId]);
        return $refId;
    }

    /**
     * The administration assigns an existing object to its group or corrects
     * it (General › Assignment). Its own permissions stay, the staff roles
     * get theirs in addition. An empty object the group has already only
     * loses its group, nothing is deleted (see problemOfGroup()).
     */
    public function assign(int $objId, int $groupRefId): void
    {
        $links = $this->links();
        $before = $links->groupOf($objId);
        $displaced = $links->objectOf($groupRefId);
        if ($displaced > 0 && $displaced !== $objId) {
            $links->disconnect($displaced);
            Staff::forget($displaced);
        }
        $links->link($objId, $groupRefId);
        Staff::forget($objId);
        $refId = GroupLink::aliveRef($objId);
        $review = $this->dic->rbac()->review();
        $current = [];
        foreach ($this->staffRoles() as $roleId) {
            $current[$roleId] = array_map('intval', $review->getActiveOperationsOfRole($refId, $roleId));
        }
        $this->grant($refId, array_keys($current), $current);
        // the members proposed as ILIAS accounts, unless somebody chose other groups
        $accounts = new AccountLinks($this->dic->database(), $objId);
        if (in_array($accounts->sources(), [[], [$before]], true)) {
            $accounts->setSources([$groupRefId]);
        }
    }

    /** Language key of why the object cannot belong to this group, null: it can. */
    public function problemOfGroup(int $objId, int $groupRefId, \ilPlugin $plugin): ?string
    {
        if (!GroupStaff::isGroup($groupRefId) || GroupTab::isOwnGroup($groupRefId)) {
            return 'cfg_assign_no_group';
        }
        $other = $this->links()->objectOf($groupRefId);
        if ($other > 0 && $other !== $objId && !(new DemoContent($this->dic->database(), $plugin))->isEmpty($other)) {
            return 'cfg_assign_taken';
        }
        return null;
    }

    /**
     * All objects outside the trash, those without a group first.
     *
     * @return array<int, array{title: string, group: int}> obj id => title and ref id of the group (0: none or gone)
     */
    public function objects(): array
    {
        $db = $this->dic->database();
        $set = $db->queryF('SELECT obj_id, title FROM object_data WHERE type = %s ORDER BY title, obj_id', ['text'], [\ilSchoolAdministrationPlugin::ID]);
        $without = [];
        $with = [];
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            if (GroupLink::aliveRef($objId) === 0) {
                continue;
            }
            $group = $this->links()->groupOf($objId);
            if (GroupStaff::isGroup($group)) {
                $with[$objId] = ['title' => (string) $row['title'], 'group' => $group];
            } else {
                $without[$objId] = ['title' => (string) $row['title'], 'group' => 0];
            }
        }
        return $without + $with;
    }

    /** An object with data but without a group has the name of this group: it is probably meant for it. */
    public function waitsForAssignment(int $groupRefId, \ilPlugin $plugin): bool
    {
        $content = new DemoContent($this->dic->database(), $plugin);
        $name = \ilObject::_lookupTitle(\ilObject::_lookupObjId($groupRefId));
        foreach ($this->objects() as $objId => $object) {
            if ($object['group'] === 0
                && (self::sameName($object['title'], $name) || self::sameName(\ilObjSchoolAdministration::lookupClassTitle($objId), $name))
                && !$content->isEmpty($objId)) {
                return true;
            }
        }
        return false;
    }

    public static function sameName(string $a, string $b): bool
    {
        $plain = static fn(string $s): string => mb_strtolower((string) preg_replace('/\s+/u', '', $s));
        return $plain($a) !== '' && $plain($a) === $plain($b);
    }

    /**
     * @param list<int> $roleIds
     * @param array<int, list<int>> $keep role id => operations it has already
     */
    private function grant(int $refId, array $roleIds, array $keep): void
    {
        $ops = array_map('intval', \ilRbacReview::_getOperationIdsByName(self::OPERATIONS));
        foreach ($roleIds as $roleId) {
            $this->dic->rbac()->admin()->grantPermission($roleId, array_values(array_unique([...($keep[$roleId] ?? []), ...$ops])), $refId);
        }
    }

    /** @return list<int> roles of the teachers and of the school management */
    private function staffRoles(): array
    {
        $roles = new EntityRoleRepository($this->dic->database());
        return array_values(array_filter(
            array_unique([...$roles->getRoles(Entity::TEACHERS), ...$roles->getRoles(Entity::MANAGEMENT)]),
            static fn(int $id): bool => $id !== (int) SYSTEM_ROLE_ID
        ));
    }

    private function links(): GroupLink
    {
        return new GroupLink($this->dic->database());
    }
}
