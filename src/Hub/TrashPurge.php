<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub;

use SchoolAdministration\Config\AccountDefaults;
use SchoolAdministration\Config\AreaAccessService;

/**
 * "Delete" in the repository only moves a SchoolAdministration object to
 * the ILIAS trash; the trash is not emptied in practice. So when ILIAS
 * raises "toTrash" (components/ILIAS/ILIASObject, listened to in
 * plugin.xml), every SchoolAdministration object without a reference
 * outside the trash loses all its data at once: entries with data
 * sources, templates, accounts (e-mail as set in the administration),
 * group and booking pool for good, and the start page rule pointing to
 * it. Also catches a hub inside a trashed category. Restoring it from
 * the trash gives an empty object.
 */
final class TrashPurge
{
    public const EVENT_COMPONENT = 'components/ILIAS/ILIASObject';
    public const EVENT = 'toTrash';

    public function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly \ilPlugin $plugin
    ) {
    }

    /** @return int number of purged objects */
    public function run(): int
    {
        $db = $this->dic->database();
        $set = $db->queryF('SELECT obj_id FROM object_data WHERE type = %s', ['text'], [\ilSchoolAdministrationPlugin::ID]);
        $purged = 0;
        while ($row = $db->fetchAssoc($set)) {
            $objId = (int) $row['obj_id'];
            $refIds = array_map('intval', array_values(\ilObject::_getAllReferences($objId)));
            if (!self::onlyInTrash($refIds, static fn(int $refId) => \ilObject::_isInTrash($refId))) {
                continue;
            }
            $this->purge($objId, $refIds);
            $purged++;
        }
        return $purged;
    }

    /** Deletes all data of the object (also used when it is deleted for good). */
    public function purge(int $objId, array $refIds): void
    {
        $db = $this->dic->database();
        (new EntryService($this->plugin, new EntryRepository($db)))->deleteAll($objId, (new AccountDefaults())->deleteMail());
        // appointments of tab "Termine" leave the group and school calendars at once (user decision 2026-12-18)
        (new \SchoolAdministration\Events\EventCalendar($db, new \SchoolAdministration\Events\EventRepository($db)))->deleteObject($objId, true);
        // the tab "Schulias" of its group offers to set it up again
        (new GroupLink($db))->delete($objId);
        // it takes part in no consultation day of another class any more
        (new \SchoolAdministration\Modules\TrainerConsultationDay\Data\DayClasses($db))->deleteObject($objId);
        $rbac = $this->dic->rbac();
        (new AreaAccessService($db, $rbac->review(), $rbac->admin()))->resetStartingPointsTo($refIds);
    }

    /**
     * True if the object has references and all of them are in the trash.
     *
     * @param list<int> $refIds
     * @param callable(int): bool $inTrash
     */
    public static function onlyInTrash(array $refIds, callable $inTrash): bool
    {
        if ($refIds === []) {
            return false;
        }
        foreach ($refIds as $refId) {
            if (!$inTrash($refId)) {
                return false;
            }
        }
        return true;
    }

    /** True if the object still has a reference outside the trash (mails, views). */
    public static function isAlive(int $objId): bool
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return true;
            }
        }
        return false;
    }
}
