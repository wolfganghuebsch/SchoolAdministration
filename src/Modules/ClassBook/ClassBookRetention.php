<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;

/**
 * Data protection of the class book (daily, in the data protection cron,
 * also when the module is switched off). A class is taken to have left the
 * school with the last period of its newest class book: all class books of
 * the object are kept until then and deleted together a set number of days
 * (default 366, a full year also in leap years) after the end of that school year (31 July). Follows the
 * rule for class books of the school authority of Lower Saxony.
 */
final class ClassBookRetention
{
    public function __construct(private readonly \ilPlugin $plugin, private readonly \ilDBInterface $db)
    {
    }

    /** First day a class book may be deleted, from the last day of all periods of the class ("Y-m-d"). */
    public static function dueOn(string $lastDay, int $keepDays): string
    {
        $year = (int) substr($lastDay, 0, 4) + (substr($lastDay, 5) > '07-31' ? 1 : 0);
        return (new \DateTimeImmutable($year . '-07-31'))->modify('+' . (max(1, $keepDays) + 1) . ' days')->format('Y-m-d');
    }

    /** @return int deleted class books */
    public function run(?string $today = null): int
    {
        $settings = new ClassBookSettings();
        if (!$settings->keepOn()) {
            return 0;
        }
        $today ??= date('Y-m-d');
        $entries = new EntryRepository($this->db);
        $service = new EntryService($this->plugin, $entries);
        $count = 0;
        foreach ((new BookRepository($this->db))->lastDays() as $objId => $books) {
            if (self::dueOn(max($books), $settings->keepDays()) > $today) {
                continue;
            }
            foreach (array_keys($books) as $entryId) {
                $entry = $entries->get($entryId, $objId);
                if ($entry !== null && $entry->module === ClassBookModule::ID) {
                    $service->delete($entry, false);
                    $count++;
                }
            }
        }
        return $count;
    }
}
