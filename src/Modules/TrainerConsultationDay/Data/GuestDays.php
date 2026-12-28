<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Hub\Entry;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;

/**
 * Consultation days of other classes as a class sees them: in "Inhalt", in
 * "Übersicht" and in the ILIAS folder. A question nobody answered before
 * the day was sent is over.
 */
final class GuestDays
{
    /** @return list<array{entry: Entry, state: string}> */
    public static function all(\ilDBInterface $db, int $objId): array
    {
        if (!ModuleRegistry::isEnabled(TrainerConsultationDayModule::ID)) {
            return [];
        }
        $lock = new DayLock($db);
        $today = date('Y-m-d');
        return array_values(array_filter(
            (new DayClasses($db))->daysOf($objId),
            static fn(array $d): bool => $d['state'] === DayClasses::ACCEPTED
                || (!self::isPast($d['entry'], $today) && !$lock->isLocked($d['entry']->id))
        ));
    }

    /** @return list<array{entry: Entry, state: string}> */
    public static function upcoming(\ilDBInterface $db, int $objId): array
    {
        $today = date('Y-m-d');
        return array_values(array_filter(self::all($db, $objId), static fn(array $d): bool => !self::isPast($d['entry'], $today)));
    }

    private static function isPast(Entry $entry, string $today): bool
    {
        return $entry->eventDate !== null && $entry->eventDate < $today;
    }
}
