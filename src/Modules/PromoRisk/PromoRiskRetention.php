<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk;

use ILIAS\ResourceStorage\Services as ResourceStorage;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\Data\SentRepository;

/**
 * Data protection of the module "Gefährdung der Versetzung" (daily, in the
 * data protection cron, also when the module is switched off): a
 * conference is deleted with its levels, return slips and sent letters a
 * set number of days after the conference date (default 365, switchable
 * in Modules › Gefährdung der Versetzung › Aufbewahrung).
 */
final class PromoRiskRetention
{
    public function __construct(
        private readonly \ilPlugin $plugin,
        private readonly \ilDBInterface $db,
        private readonly ResourceStorage $irss
    ) {
    }

    /** @return int deleted conferences */
    public function run(): int
    {
        $settings = new PromoRiskSettings();
        if (!$settings->keepOn()) {
            return 0;
        }
        $repo = new PrRepository($this->db);
        $entries = new EntryRepository($this->db);
        $service = new EntryService($this->plugin, $entries);
        $count = 0;
        foreach ($repo->olderThan($settings->keepDays()) as $entryId) {
            $entry = $entries->get($entryId, $entries->objIdOf($entryId));
            if ($entry !== null && $entry->module === PromoRiskModule::ID) {
                $service->delete($entry, false);
            } else {
                // left over without its entry
                (new SentRepository($this->db, $this->irss))->deleteForEntry($entryId);
                $repo->delete($entryId);
            }
            $count++;
        }
        return $count;
    }
}
