<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;

/**
 * Data protection of the module Notenabfrage (daily, in the data protection
 * cron, always): a query is deleted with all grades and its hub entry
 * "Löschen nach (Tage)" after its deadline (without a deadline: after its
 * last activity).
 */
final class GradeRetention
{
    public function __construct(private readonly \ilPlugin $plugin, private readonly \ilDBInterface $db)
    {
    }

    /** @return int deleted queries */
    public function run(?int $now = null): int
    {
        $repo = new QueryRepository($this->db);
        $entries = new EntryRepository($this->db);
        $service = new EntryService($this->plugin, $entries);
        $count = 0;
        if (!(new GradeSettings())->keepOn()) {
            return 0;
        }
        foreach ($repo->dueForDeletion((new GradeSettings())->keepDays(), $now) as $entryId) {
            $entry = $entries->get($entryId, $entries->objIdOf($entryId));
            if ($entry !== null && $entry->module === GradesModule::ID) {
                $service->delete($entry, false);
            } else {
                // left over without its entry
                $repo->delete($entryId);
            }
            $count++;
        }
        return $count;
    }
}
