<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Booking;

use SchoolAdministration\Accounts\AccountRepository;
use SchoolAdministration\Config\AreaAccessService;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Config\RoleCatalog;
use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Team;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\TeamRepository;

/**
 * "Set up booking" with native ILIAS objects, the way core creates them
 * (no booking logic of its own):
 * - ONE closed group in the home category,
 * - EXACTLY ONE booking pool WITHOUT schedule in the group (the core list
 *   with "Book" per object; overall limit = max. bookings per trainer),
 * - per team and appointment one booking object ("Team 1 · 13:30–14:00 ·
 *   Room 104", one item); the plugin remembers team and time (SlotObject),
 * - the teachers of the teams become administrators of the group (groups
 *   only know administrators and members; this gives them the pool),
 * - the start page of the company role (core start page per role),
 * - trainers book ONLY in the plugin's booking view: their roles (group
 *   member role, company roles) get no permission on the pool, the group
 *   gets a web link "Book appointments" to the booking view.
 * Nothing is created twice: the ref ids are stored, "Update" adds missing
 * appointments and rewrites texts; an object with a reservation is never
 * changed or deleted; objects without reservation whose team or time is
 * gone are removed. A pool from before 0.20.0 (with schedule) stays read
 * only and must be deleted and created again.
 */
final class BookingSetupService
{
    public const CREATE = 'create';
    public const UPDATE = 'update';

    /** State of the group of the entry. */
    public const GROUP_NONE = 'none';
    public const GROUP_OK = 'ok';
    public const GROUP_TRASH = 'trash';
    public const GROUP_DELETED = 'deleted';

    public function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly Entry $entry,
        private readonly DaySettings $day,
        private readonly BookingSetupRepository $repo,
        private readonly TeamRepository $teams
    ) {
    }

    public function setup(): BookingSetup
    {
        return $this->repo->get($this->entry->id);
    }

    public function groupExists(BookingSetup $setup): bool
    {
        return $this->exists($setup->grpRefId, 'grp');
    }

    /** Not created / ok / in the trash / deleted for good (the stored ref id is gone). */
    public function groupState(BookingSetup $setup): string
    {
        return self::stateOf(
            $setup->grpRefId,
            $this->groupExists($setup),
            $setup->grpRefId > 0 && \ilObject::_isInTrash($setup->grpRefId)
        );
    }

    public static function stateOf(int $refId, bool $exists, bool $inTrash): string
    {
        return match (true) {
            $refId <= 0 => self::GROUP_NONE,
            $exists => self::GROUP_OK,
            $inTrash => self::GROUP_TRASH,
            default => self::GROUP_DELETED,
        };
    }

    /**
     * Restores the group from the trash to where it was, with its content
     * (pool, web link), the way the core trash does it
     * (ilRepositoryTrashGUI::restoreObjects); then a pool trashed on its
     * own. Throws if core refuses (for example without create permission).
     */
    public function restoreGroup(BookingSetup $setup): void
    {
        if ($this->groupState($setup) !== self::GROUP_TRASH) {
            return;
        }
        $this->restoreFromTrash($setup->grpRefId);
        if ($setup->poolRefId > 0 && \ilObject::_isInTrash($setup->poolRefId)) {
            $this->restoreFromTrash($setup->poolRefId);
        }
        $this->ensureOnline($setup->grpRefId);
        $this->ensureOnline($setup->poolRefId);
        $this->syncAccounts($setup);
    }

    private function restoreFromTrash(int $refId): void
    {
        $queries = new \ilTreeTrashQueries();
        if ($queries->isTrashedTrash([$refId])) {
            throw new \RuntimeException('trashed trash');
        }
        $target = (int) $queries->findRepositoryLocationForDeletedNode($refId);
        if ($target <= 0) {
            throw new \RuntimeException('no location');
        }
        \ilRepUtil::restoreObjects($target, [$refId]);
    }

    /**
     * All plugin accounts of the entry are members of the current group and
     * have the company role (again), for example after a new or restored group.
     * Idempotent; returns the number of changes.
     */
    public function syncAccounts(BookingSetup $setup): int
    {
        if (!$this->groupExists($setup)) {
            return 0;
        }
        $participants = \ilGroupParticipants::_getInstanceByObjId((int) \ilObject::_lookupObjId($setup->grpRefId));
        $companyRole = (new AutoCodes($this->dic->database()))->role($this->entry->id);
        $review = $this->dic->rbac()->review();
        $changes = 0;
        foreach (array_keys((new AccountRepository($this->dic->database()))->byEntry($this->entry->id)) as $userId) {
            $userId = (int) $userId;
            if (\ilObject::_lookupType($userId) !== 'usr') {
                continue;
            }
            if (!$participants->isAssigned($userId)) {
                $participants->add($userId, \ilParticipants::IL_GRP_MEMBER);
                $changes++;
            }
            if ($companyRole !== null && !$review->isAssigned($userId, $companyRole)) {
                $this->dic->rbac()->admin()->assignUser($companyRole, $userId);
                $changes++;
            }
        }
        return $changes;
    }

    public function poolExists(BookingSetup $setup): bool
    {
        return $this->exists($setup->poolRefId, 'book');
    }

    /**
     * Pool view of a team: its appointment objects in the pool of the
     * entry; an old pool with schedule: the team's one object; else the
     * team's own old pool (read only).
     *
     * @param list<SlotObject> $slotObjects of the entry
     */
    public static function poolOfTeam(Team $team, BookingSetup $setup, array $slotObjects): ?BookingPool
    {
        if ($setup->poolRefId > 0) {
            $ids = array_values(array_map(
                static fn(SlotObject $o) => $o->objectId,
                array_filter($slotObjects, static fn(SlotObject $o) => $o->teamId === $team->id)
            ));
            if ($ids !== []) {
                return BookingPool::get($setup->poolRefId, $ids);
            }
            if ($team->bookObjId > 0) {
                return BookingPool::get($setup->poolRefId, [$team->bookObjId]);
            }
        }
        return BookingPool::get($team->poolRefId);
    }

    /** The pool of the entry still has a schedule (created before 0.20.0). */
    public function poolHasSchedule(BookingSetup $setup): bool
    {
        return $this->poolExists($setup) && (BookingPool::get($setup->poolRefId)?->hasSchedule() ?? false);
    }

    /**
     * Reasons why nothing can be created yet (lang keys), empty if ready.
     *
     * @return list<string>
     */
    public function problems(BookingSetup $setup): array
    {
        $problems = [];
        if ($this->entry->eventDate === null) {
            $problems[] = 'bks_need_date';
        }
        if ($this->day->getSlotCount() <= 0) {
            $problems[] = 'bks_need_slots';
        }
        if ($this->teams->getByEntry($this->entry->id) === []) {
            $problems[] = 'bks_need_teams';
        }
        // never a second group while the first one is in the trash
        if ($this->groupState($setup) === self::GROUP_TRASH) {
            $problems[] = 'bks_group_in_trash';
        } elseif (!$this->groupExists($setup)) {
            if (!$this->exists($setup->catRefId, 'cat')) {
                $problems[] = 'bks_need_category';
            } elseif (!$this->dic->access()->checkAccess('create_grp', '', $setup->catRefId)) {
                $problems[] = 'bks_no_create';
            }
        }
        if ($this->poolHasSchedule($setup)) {
            $problems[] = 'bks_pool_has_schedule';
        }
        return $problems;
    }

    /**
     * What "Create now" / "Update" would do.
     *
     * @return array{group: string, pool: string, slots: array{create: list<array{team: int, from: string, to: string}>, update: list<SlotObject>, keep: list<SlotObject>, remove: list<SlotObject>, orphans: list<SlotObject>}, admins: list<int>}
     */
    public function plan(BookingSetup $setup): array
    {
        $group = $this->groupExists($setup) ? self::UPDATE : self::CREATE;
        $pool = self::poolAction($group === self::UPDATE, $this->poolExists($setup));
        $teams = $this->teams->getByEntry($this->entry->id);
        $slots = SlotPlan::slots($this->day->start, $this->day->end, $this->day->slotMinutes);
        $existing = $pool === self::UPDATE ? $this->existingSlotObjects($setup) : [];
        $admins = [];
        foreach ($teams as $team) {
            foreach ($team->userIds as $userId) {
                $admins[$userId] = $userId;
            }
        }
        return [
            'group' => $group,
            'pool' => $pool,
            'slots' => SlotSync::plan(
                array_map(static fn(Team $t) => $t->id, $teams),
                $slots,
                $existing,
                fn(int $objectId) => $this->hasBookings($objectId)
            ),
            'admins' => array_values($admins),
        ];
    }

    /**
     * The times or teams of the day changed after "Create" / "Update": the
     * booking list lacks appointments or still has ones that no longer fit
     * (booked ones stay on purpose and do not count).
     */
    public function slotsOutdated(BookingSetup $setup): bool
    {
        $teamIds = array_map(static fn(Team $t) => $t->id, $this->teams->getByEntry($this->entry->id));
        $slots = SlotPlan::slots($this->day->start, $this->day->end, $this->day->slotMinutes);
        if ($teamIds === [] || $slots === [] || $this->poolHasSchedule($setup)) {
            return false;
        }
        $plan = SlotSync::plan($teamIds, $slots, $this->existingSlotObjects($setup), static fn(int $objectId) => false);
        if ($plan['create'] !== []) {
            return true;
        }
        foreach ($plan['remove'] as $object) {
            if (!$this->hasBookings($object->objectId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Only title, description and columns of the existing appointments, for
     * a new room on a locked day: nothing is created or removed, the
     * reservations are not touched.
     *
     * @param callable(Team): array{team: string, room: string, teachers: string} $texts
     */
    public function rewriteTexts(BookingSetup $setup, callable $texts, PoolColumns $columns): void
    {
        if (!$this->poolExists($setup)) {
            return;
        }
        $poolObjId = (int) \ilObject::_lookupObjId($setup->poolRefId);
        try {
            $columnIds = $columns->ensure($poolObjId);
        } catch (\Throwable) {
            $columnIds = null;
        }
        $teams = [];
        foreach ($this->teams->getByEntry($this->entry->id) as $team) {
            $teams[$team->id] = $team;
        }
        foreach ($this->existingSlotObjects($setup) as $object) {
            if (isset($teams[$object->teamId])) {
                $this->writeSlot($poolObjId, $object->objectId, $texts($teams[$object->teamId]), $object->from, $object->to, $columns, $columnIds);
            }
        }
    }

    /**
     * Group and pool are named after the date ("Sprechtag 12.02.2027"): the
     * new date also there, unless somebody gave them another title.
     */
    public function renameObjects(BookingSetup $setup, string $old, string $new): void
    {
        foreach ([[$this->groupExists($setup), $setup->grpRefId], [$this->poolExists($setup), $setup->poolRefId]] as [$exists, $refId]) {
            if (!$exists || $old === $new) {
                continue;
            }
            $object = \ilObjectFactory::getInstanceByRefId($refId, false);
            if ($object instanceof \ilObject && $object->getTitle() === $old) {
                $object->setTitle($new);
                $object->update();
            }
        }
    }

    /**
     * Creates or updates everything of the plan.
     *
     * Booked appointments get new texts too (title, description, columns),
     * their reservations are not touched.
     *
     * @param callable(Team): array{team: string, room: string, teachers: string} $texts short team label, room, description
     * @return array{created: int, updated: int, kept: int, removed: int, columns: bool}
     */
    public function apply(BookingSetup $setup, string $title, string $description, callable $texts, PoolColumns $columns): array
    {
        if ($this->problems($setup) !== []) {
            throw new \RuntimeException('not ready');
        }
        $plan = $this->plan($setup);
        $result = ['created' => 0, 'updated' => 0, 'kept' => count($plan['slots']['keep']) + count($plan['slots']['orphans']), 'removed' => 0];
        if ($plan['group'] === self::CREATE) {
            $setup->grpRefId = $this->createGroup($setup->catRefId, $title, $description);
            $result['created']++;
        }
        if ($plan['pool'] === self::CREATE) {
            $setup->poolRefId = $this->createPool($setup->grpRefId, $title, $setup->maxBookings);
            $result['created']++;
        } else {
            $this->updatePoolLimit($setup->poolRefId, $setup->maxBookings);
        }
        $this->repo->save($setup);
        // ILIAS 10 creates groups offline (ilObject::create): members would get "no access"
        $this->ensureOnline($setup->grpRefId);
        $this->ensureOnline($setup->poolRefId);

        $poolObjId = (int) \ilObject::_lookupObjId($setup->poolRefId);
        // columns Team / Room in the core list; without them the room goes into the title
        try {
            $columnIds = $columns->ensure($poolObjId);
        } catch (\Throwable $e) {
            $this->dic->logger()->root()->warning('xsa pool columns: ' . $e->getMessage());
            $columnIds = null;
        }
        $result['columns'] = $columnIds !== null;
        $write = fn(int $objectId, Team $team, string $from, string $to): int
            => $this->writeSlot($poolObjId, $objectId, $texts($team), $from, $to, $columns, $columnIds);
        $teams = [];
        foreach ($this->teams->getByEntry($this->entry->id) as $team) {
            $teams[$team->id] = $team;
        }
        $slotRepo = new SlotObjectRepository($this->dic->database());
        foreach ($plan['slots']['create'] as $c) {
            $objectId = $write(0, $teams[$c['team']], $c['from'], $c['to']);
            $slotRepo->add(new SlotObject($objectId, $this->entry->id, $c['team'], $c['from'], $c['to']));
            $result['created']++;
        }
        // booked appointments get new texts too; the booking itself is not touched
        foreach ($plan['slots']['update'] as $object) {
            $write($object->objectId, $teams[$object->teamId], $object->from, $object->to);
            $result['updated']++;
        }
        foreach ($plan['slots']['keep'] as $object) {
            $write($object->objectId, $teams[$object->teamId], $object->from, $object->to);
        }
        $removed = [];
        foreach ($plan['slots']['remove'] as $object) {
            // only without reservation (checked in the plan, checked again here)
            if (!$this->hasBookings($object->objectId)) {
                (new \ilBookingObject($object->objectId))->delete();
                $removed[] = $object->objectId;
            }
        }
        $slotRepo->delete($removed);
        $result['removed'] = count($removed);

        $participants = \ilGroupParticipants::_getInstanceByObjId((int) \ilObject::_lookupObjId($setup->grpRefId));
        foreach ($plan['admins'] as $userId) {
            if (!$participants->isAdmin($userId)) {
                $participants->add($userId, \ilParticipants::IL_GRP_ADMIN);
            }
        }
        $this->applyLoginTarget($setup);
        // existing accounts also in a new group (after it was deleted)
        $this->syncAccounts($setup);
        $this->hidePoolFromTrainers($setup);
        $this->ensureBookingLink($setup);
        // also repairs a link created offline by an older version
        $this->ensureOnline($this->bookingLinkRefId($setup));
        // start page and link open this object: offline, ILIAS loops back to the start page
        $this->ensureHubOnline();
        return $result;
    }

    /** Import id of the web link "Book appointments" in the group (core field, nothing stored by the plugin). */
    public function bookingLinkImportId(): string
    {
        return 'xsa_tcd_link_' . $this->entry->id;
    }

    /** Ref id of the web link "Book appointments" in the group of the entry, 0 if there is none. */
    public function bookingLinkRefId(BookingSetup $setup): int
    {
        $objId = \ilObject::_lookupObjIdByImportId($this->bookingLinkImportId());
        if ($objId <= 0 || !$this->groupExists($setup)) {
            return 0;
        }
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            $refId = (int) $refId;
            if ($this->exists($refId, 'webr') && (int) $this->dic->repositoryTree()->getParentId($refId) === $setup->grpRefId) {
                return $refId;
            }
        }
        return 0;
    }

    /**
     * Web link "Book appointments" in the group to the booking view (an
     * internal link "xsa|<ref id>", like a link created in the core form).
     */
    private function ensureBookingLink(BookingSetup $setup): void
    {
        $hub = $this->hubRefId();
        if ($hub === null || !$this->groupExists($setup) || $this->bookingLinkRefId($setup) > 0) {
            return;
        }
        $plugin = $this->dic['component.factory']->getPlugin('xsa');
        $title = $plugin->txt('bks_link_title');
        $link = new \ilObjLinkResource();
        $link->setTitle($title);
        $link->setDescription($plugin->txt('bks_link_desc'));
        $link->setImportId($this->bookingLinkImportId());
        $link->create();
        $link->createReference();
        $link->putInTree($setup->grpRefId);
        $link->setPermissions($setup->grpRefId);
        // ILIAS 10 creates it offline: the trainers would not see it
        $link->setOfflineStatus(false);
        $link->update();
        (new \ilWebLinkDatabaseRepository($link->getId()))->createItem(
            new \ilWebLinkDraftItem(true, $title, null, 'xsa|' . $hub, true, [])
        );
    }

    /**
     * Roles of the trainers: the member role of the group and the company
     * roles (Administration > Roles). Teachers are group administrators
     * and keep the pool.
     *
     * @return list<int>
     */
    public function trainerRoles(BookingSetup $setup): array
    {
        $rbac = $this->dic->rbac();
        $roles = (new RoleCatalog($rbac->review()))->filterValid((new EntityRoleRepository($this->dic->database()))->getRoles(Audience::entity($this->day->audience)));
        if ($this->groupExists($setup)) {
            $member = (new \ilObjGroup($setup->grpRefId, true))->getDefaultMemberRole();
            if ($member > 0) {
                $roles[] = $member;
            }
        }
        return array_values(array_unique(array_map('intval', $roles)));
    }

    /** True if a role of the trainers can still see the pool ("Update" hides it). */
    public function poolVisibleToTrainers(BookingSetup $setup): bool
    {
        if (!$this->poolExists($setup)) {
            return false;
        }
        $review = $this->dic->rbac()->review();
        foreach ($this->trainerRoles($setup) as $roleId) {
            if ($review->getActiveOperationsOfRole($setup->poolRefId, $roleId) !== []) {
                return true;
            }
        }
        return false;
    }

    /** Trainers book only in the plugin's booking view: no permission of their roles on the pool. */
    private function hidePoolFromTrainers(BookingSetup $setup): void
    {
        if (!$this->poolExists($setup)) {
            return;
        }
        $admin = $this->dic->rbac()->admin();
        foreach ($this->trainerRoles($setup) as $roleId) {
            $admin->revokePermission($setup->poolRefId, $roleId);
        }
    }

    /** @return list<SlotObject> appointment objects of the entry that still exist in its pool */
    private function existingSlotObjects(BookingSetup $setup): array
    {
        $inPool = $this->objectsOf($setup->poolRefId);
        return array_values(array_filter(
            (new SlotObjectRepository($this->dic->database()))->byEntry($this->entry->id),
            static fn(SlotObject $o) => isset($inPool[$o->objectId])
        ));
    }

    /** Ref id the company role starts at after login (null = dashboard), before conflicts. */
    public function loginRefId(BookingSetup $setup): ?int
    {
        return $setup->loginTarget === BookingSetup::LOGIN_VIEW ? $this->hubRefId() : null;
    }

    /**
     * Start page the company role really gets: the booking view of this
     * object, or the dashboard if another SchoolAdministration object with a
     * current consultation day also wants the start page of the same role.
     *
     * @param list<string> $otherObjects titles of those other objects
     */
    public static function resolveLoginTarget(string $loginTarget, ?int $hubRefId, array $otherObjects): ?int
    {
        if ($loginTarget !== BookingSetup::LOGIN_VIEW || $hubRefId === null || $otherObjects !== []) {
            return null;
        }
        return $hubRefId;
    }

    /** Start page after the conflict check (null = dashboard). */
    public function effectiveLoginRefId(BookingSetup $setup): ?int
    {
        return self::resolveLoginTarget($setup->loginTarget, $this->hubRefId(), $this->otherStartPageObjects($setup));
    }

    /**
     * Titles of OTHER SchoolAdministration objects (not deleted) with a
     * current consultation day (today or later) that is set up and wants
     * the booking view as start page of the company role. Empty if this
     * entry itself does not want the booking view.
     *
     * @return list<string>
     */
    public function otherStartPageObjects(BookingSetup $setup): array
    {
        if ($setup->loginTarget !== BookingSetup::LOGIN_VIEW) {
            return [];
        }
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT DISTINCT e.obj_id, b.grp_ref_id FROM xsa_tcd_booking b JOIN xsa_entry e ON e.id = b.entry_id '
            . 'LEFT JOIN xsa_tcd_day d ON d.entry_id = b.entry_id '
            . 'WHERE b.login_target = %s AND e.obj_id <> %s AND e.event_date >= %s AND b.grp_ref_id > 0 '
            // companies and parents have different roles, each with its own start page
            . 'AND CASE WHEN COALESCE(d.audience, %s) = %s THEN 1 ELSE 0 END = %s',
            ['text', 'integer', 'date', 'text', 'text', 'integer'],
            [BookingSetup::LOGIN_VIEW, $this->entry->objId, date('Y-m-d'), Audience::COMPANIES, Audience::COMPANIES, $this->day->forParents() ? 0 : 1]
        );
        $titles = [];
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            if (!$this->exists((int) $row['grp_ref_id'], 'grp')) {
                continue;
            }
            foreach (\ilObject::_getAllReferences($objId) as $refId) {
                if ($this->exists((int) $refId, 'xsa')) {
                    $titles[$objId] = (string) \ilObject::_lookupTitle($objId);
                    break;
                }
            }
        }
        return array_values($titles);
    }

    /** Core start page per role for the company roles (Administration > Roles); also on "Save" in the fine settings. */
    public function applyLoginTarget(BookingSetup $setup): void
    {
        $access = $this->areaAccess();
        $hub = $this->hubRefId();
        foreach ($this->companyRoles() as $roleId) {
            // the booking view lives in the SchoolAdministration object: trainers may read it
            if ($hub !== null) {
                $access->grant($roleId, $hub, AreaAccessService::ACCESS_OPERATIONS);
            }
            // another object with a current day wants it too: dashboard, never silently overwrite
            $access->setStartingPoint($roleId, $this->effectiveLoginRefId($setup));
        }
        // ILIAS only opens the object if every category above it may be read
        $this->grantPathAccess();
    }

    /**
     * Why the start page after login would not work for the trainers (lang
     * key and its sprintf arguments), null if it works. $beforeApply: the
     * preview of "Update", which sets the rule and puts the objects online.
     *
     * @return array{0: string, 1: list<string|int>}|null
     */
    public function startPageIssue(BookingSetup $setup, bool $beforeApply): ?array
    {
        $roles = $this->companyRoles();
        if ($roles === []) {
            return null;
        }
        $others = $this->otherStartPageObjects($setup);
        if ($others !== []) {
            return ['bks_login_issue_conflict', [implode(', ', array_map(static fn(string $t) => '„' . $t . '“', $others))]];
        }
        $target = $this->loginRefId($setup);
        if (!$beforeApply && $target !== null) {
            $offline = $target === $this->hubRefId()
                ? $this->hubOffline()
                : \ilObject::lookupOfflineStatus((int) \ilObject::_lookupObjId($target));
            if ($offline) {
                return ['bks_login_issue_offline', []];
            }
        }
        if ($target !== null) {
            $blocked = array_values(array_filter(
                $this->missingPathAccess(),
                fn(int $refId) => !$this->dic->access()->checkAccess('edit_permission', '', $refId)
            ));
            if ($blocked !== []) {
                return ['bks_login_issue_path', [implode(', ', array_map(
                    static fn(int $refId) => '„' . \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) . '“',
                    $blocked
                ))]];
            }
        }
        $access = $this->areaAccess();
        $rules = $access->getRoleRules();
        if (!$beforeApply) {
            foreach ($roles as $roleId) {
                if (!$access->isStartingPointSet($roleId, $target)) {
                    return ['bks_login_issue_rule', []];
                }
            }
        }
        // "Update" adds a missing rule at the end, like core does
        foreach ($roles as $roleId) {
            $rules[$roleId] ??= ['id' => 0, 'type' => 0, 'ref_id' => 0, 'ids' => []];
        }
        $review = $this->dic->rbac()->review();
        $personalEnabled = $this->dic->settings()->get('usr_starting_point_personal') === '1';
        $accounts = [];
        foreach (array_keys((new AccountRepository($this->dic->database()))->byEntry($this->entry->id)) as $userId) {
            if (\ilObject::_lookupType((int) $userId) !== 'usr') {
                continue;
            }
            $accounts[(int) $userId] = [
                'roles' => array_map('intval', $review->assignedRoles((int) $userId)),
                'personal' => $personalEnabled && (int) \ilObjUser::_lookupPref((int) $userId, 'usr_starting_point') !== 0,
            ];
        }
        $count = self::accountConflicts($rules, $roles, $accounts);
        if ($count['personal'] > 0) {
            return ['bks_login_issue_personal', [$count['personal']]];
        }
        if ($count['role'] > 0) {
            return ['bks_login_issue_role', [$count['role']]];
        }
        return null;
    }

    /**
     * Accounts where core would not use the company start page: a personal
     * start page (it comes first) or an earlier rule of another role.
     *
     * @param array<int, array{id: int, type: int, ref_id: int, ids: list<int>}> $rules core order
     * @param list<int> $companyRoles
     * @param array<int, array{roles: list<int>, personal: bool}> $accounts
     * @return array{personal: int, role: int}
     */
    public static function accountConflicts(array $rules, array $companyRoles, array $accounts): array
    {
        $count = ['personal' => 0, 'role' => 0];
        foreach ($accounts as $account) {
            // only accounts with a company role get the company start page
            if (array_intersect($account['roles'], $companyRoles) === []) {
                continue;
            }
            if ($account['personal']) {
                $count['personal']++;
            } elseif (!in_array(AreaAccessService::winningRole($rules, $account['roles']), $companyRoles, true)) {
                $count['role']++;
            }
        }
        return $count;
    }

    /**
     * Categories above the SchoolAdministration object (from the repository
     * root down) where a company role lacks "visible" or "read". Without
     * them ILIAS does not open the booking view and the start page after
     * login falls back to another page.
     *
     * @return list<int> ref ids, top first
     */
    public function missingPathAccess(): array
    {
        $hub = $this->hubRefId();
        $roles = $this->companyRoles();
        if ($hub === null || $roles === []) {
            return [];
        }
        $access = $this->areaAccess();
        $missing = [];
        foreach ($this->pathAbove($hub) as $refId) {
            foreach ($roles as $roleId) {
                if (!$access->hasAccess($roleId, $refId)) {
                    $missing[] = $refId;
                    break;
                }
            }
        }
        return $missing;
    }

    /**
     * Grants "visible" and "read" to the company roles on the categories
     * above the object, where the current user may change permissions
     * (edit_permission, like the core permission tab).
     *
     * @return list<int> ref ids still missing (no right to change them)
     */
    public function grantPathAccess(): array
    {
        $access = $this->areaAccess();
        $left = [];
        foreach ($this->missingPathAccess() as $refId) {
            if (!$this->dic->access()->checkAccess('edit_permission', '', $refId)) {
                $left[] = $refId;
                continue;
            }
            foreach ($this->companyRoles() as $roleId) {
                if (!$access->hasAccess($roleId, $refId)) {
                    $access->grant($roleId, $refId, AreaAccessService::ACCESS_OPERATIONS);
                }
            }
        }
        return $left;
    }

    /** @return list<int> ref ids from the repository root down to the parent of $refId */
    private function pathAbove(int $refId): array
    {
        $tree = $this->dic->repositoryTree();
        $path = array_map('intval', $tree->getPathId($refId));
        return array_values(array_filter($path, static fn(int $id) => $id !== $refId));
    }

    /** @return list<int> valid global roles of the companies, on a day for parents of the parents */
    private function companyRoles(): array
    {
        $review = $this->dic->rbac()->review();
        return array_values((new RoleCatalog($review))->filterValid((new EntityRoleRepository($this->dic->database()))->getRoles(Audience::entity($this->day->audience))));
    }

    private function areaAccess(): AreaAccessService
    {
        $rbac = $this->dic->rbac();
        return new AreaAccessService($this->dic->database(), $rbac->review(), $rbac->admin());
    }

    /** Ref id of the SchoolAdministration object of the entry (not in the trash). */
    public function hubRefId(): ?int
    {
        foreach (\ilObject::_getAllReferences($this->entry->objId) as $refId) {
            if ($this->exists((int) $refId, 'xsa')) {
                return (int) $refId;
            }
        }
        return null;
    }

    /** Action for the pool: a new one when there is no group or no pool (also after "Reset booking pool"). */
    public static function poolAction(bool $groupExists, bool $poolExists): string
    {
        return $groupExists && $poolExists ? self::UPDATE : self::CREATE;
    }

    /** Closed group without self-registration, the way core does it (ilObjGroupGUI::afterSave). */
    private function createGroup(int $parentRefId, string $title, string $description): int
    {
        $group = new \ilObjGroup();
        $group->setTitle($title);
        $group->setDescription($description);
        $group->setGroupType(\ilGroupConstants::GRP_TYPE_CLOSED);
        $group->setRegistrationType(\ilGroupConstants::GRP_REGISTRATION_DEACTIVATED);
        $group->create();
        $group->createReference();
        $group->putInTree($parentRefId);
        $group->setPermissions($parentRefId);
        $group->updateGroupType(\ilGroupConstants::GRP_TYPE_CLOSED);
        if ($this->day->forParents()) {
            // parents do not see each other's names (only stored by update())
            $group->setShowMembers(false);
            $group->update();
        }

        $sort = new \ilContainerSortingSettings($group->getId());
        $sort->setSortMode(\ilContainer::SORT_TITLE);
        $sort->update();

        $userId = $this->dic->user()->getId();
        $members = \ilGroupParticipants::_getInstanceByObjId($group->getId());
        $members->add($userId, \ilParticipants::IL_GRP_ADMIN);
        $members->updateNotification($userId, (bool) $this->dic->settings()->get('mail_grp_admin_notification', '1'));
        $members->updateContact($userId, true);
        return $group->getRefId();
    }

    /** Online booking pool without schedule (like ilObjBookingPoolGUI::save), overall limit per user. */
    private function createPool(int $parentRefId, string $title, int $maxBookings): int
    {
        $pool = new \ilObjBookingPool();
        $pool->setTitle($title);
        $pool->setScheduleType(\ilObjBookingPool::TYPE_NO_SCHEDULE);
        $pool->setOverallLimit($maxBookings);
        $pool->create();
        $pool->createReference();
        $pool->putInTree($parentRefId);
        $pool->setPermissions($parentRefId);
        $pool->setOfflineStatus(false);
        $pool->update();
        return $pool->getRefId();
    }

    /** Group, pool and web link must be online, else the trainers get "Kein Zugriff gewährt" or do not see the link. */
    private function ensureOnline(int $refId): void
    {
        if ($refId <= 0) {
            return;
        }
        $object = \ilObjectFactory::getInstanceByRefId($refId, false);
        if ($object instanceof \ilObject && $object->supportsOfflineHandling() && $object->getOfflineStatus()) {
            $object->setOfflineStatus(false);
            $object->update();
        }
    }

    /**
     * Objects that must be online: group, pool and the web link "Book
     * appointments" (ref ids > 0 only).
     *
     * @return list<int>
     */
    public static function onlineTargets(BookingSetup $setup, int $linkRefId): array
    {
        return array_values(array_filter([$setup->grpRefId, $setup->poolRefId, $linkRefId], static fn(int $id) => $id > 0));
    }

    /** True if this SchoolAdministration object is offline (trainers cannot open the booking view). */
    public function hubOffline(): bool
    {
        return !\ilObjSchoolAdministrationAccess::checkOnline($this->entry->objId);
    }

    private function ensureHubOnline(): void
    {
        $hub = $this->hubRefId();
        if ($hub === null || !$this->hubOffline()) {
            return;
        }
        $object = new \ilObjSchoolAdministration($hub);
        $object->setOnline(true);
        $object->update();
    }

    /** Offline group, pool, web link or this object (shown in the preview, fixed by "Update"). */
    public function offlineObjects(BookingSetup $setup): int
    {
        $count = $this->hubRefId() !== null && $this->hubOffline() ? 1 : 0;
        foreach (self::onlineTargets($setup, $this->bookingLinkRefId($setup)) as $refId) {
            if ($refId > 0 && \ilObject::_exists($refId, true) && \ilObject::lookupOfflineStatus((int) \ilObject::_lookupObjId($refId))) {
                $count++;
            }
        }
        return $count;
    }

    private function updatePoolLimit(int $poolRefId, int $maxBookings): void
    {
        $pool = new \ilObjBookingPool($poolRefId, true);
        if ((int) $pool->getOverallLimit() !== $maxBookings) {
            $pool->setOverallLimit($maxBookings);
            $pool->update();
        }
    }

    /** One appointment = one booking object with one item, no schedule (like ilBookingObjectGUI). */
    private function createObject(int $poolObjId, string $title, string $description): int
    {
        $object = new \ilBookingObject();
        $object->setPoolId($poolObjId);
        $object->setTitle($title);
        $object->setDescription($description);
        $object->setNrOfItems(1);
        $object->save();
        return $object->getId();
    }

    /**
     * One appointment object with its texts; $objectId 0 = a new one.
     *
     * @param array{team: string, room: string, teachers: string} $t
     * @param array|null $columnIds null = the pool has no columns, the room goes into the title
     */
    private function writeSlot(int $poolObjId, int $objectId, array $t, string $from, string $to, PoolColumns $columns, ?array $columnIds): int
    {
        $title = SlotSync::title($t['team'], $from, $to, $columnIds === null ? $t['room'] : '');
        if ($objectId > 0) {
            $this->updateObject($objectId, $title, $t['teachers']);
        } else {
            $objectId = $this->createObject($poolObjId, $title, $t['teachers']);
        }
        if ($columnIds !== null) {
            $columns->write($poolObjId, $objectId, $columnIds, $t['team'], $t['room']);
        }
        return $objectId;
    }

    /** Only title and description; reservations are not touched. */
    private function updateObject(int $objectId, string $title, string $description): void
    {
        $object = new \ilBookingObject($objectId);
        $object->setTitle($title);
        $object->setDescription($description);
        $object->update();
    }

    private function hasBookings(int $objectId): bool
    {
        $list = \ilBookingReservation::getList([$objectId], 1, 0, ['status' => -\ilBookingReservation::STATUS_CANCELLED]);
        return (int) ($list['counter'] ?? count($list['data'] ?? [])) > 0;
    }

    /** @return array<int, string> booking object id => title */
    private function objectsOf(int $poolRefId): array
    {
        $objects = [];
        foreach (\ilBookingObject::getList((int) \ilObject::_lookupObjId($poolRefId)) as $o) {
            $objects[(int) $o['booking_object_id']] = (string) $o['title'];
        }
        return $objects;
    }

    private function exists(int $refId, string $type): bool
    {
        return $refId > 0
            && $this->dic->repositoryTree()->isInTree($refId)
            && !\ilObject::_isInTrash($refId)
            && \ilObject::_lookupType($refId, true) === $type;
    }
}
