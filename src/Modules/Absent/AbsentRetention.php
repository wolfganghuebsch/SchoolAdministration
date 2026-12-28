<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent;

use ILIAS\ResourceStorage\Services as ResourceStorage;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\EntryService;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\Modules\Absent\Procedure\AttachmentRepository;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;

/**
 * Data protection of the Absentismus module (daily, in the data protection
 * cron): procedures are deleted a set number of days after "Abgeschlossen",
 * classes without activity with all their data; attachments with them.
 * Uploads of forms never saved go too.
 */
final class AbsentRetention
{
    public function __construct(
        private readonly \ilPlugin $plugin,
        private readonly \ilDBInterface $db,
        private readonly ResourceStorage $irss,
        private readonly AbsentSettings $settings = new AbsentSettings()
    ) {
    }

    /** @return list<int> ids of closed procedures due for deletion */
    public function dueCases(?int $now = null): array
    {
        $limit = ($now ?? time()) - $this->settings->keepCaseDays() * 86400;
        $set = $this->db->queryF(
            'SELECT id FROM xsa_abs_case WHERE status = %s AND closed > 0 AND closed < %s',
            ['text', 'integer'],
            ['closed', $limit]
        );
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /** @return list<int> entry ids of classes without activity for too long */
    public function dueClasses(?int $now = null): array
    {
        $limit = ($now ?? time()) - $this->settings->keepClassDays() * 86400;
        $set = $this->db->queryF(
            'SELECT entry_id FROM xsa_abs_class WHERE last_activity > 0 AND last_activity < %s',
            ['integer'],
            [$limit]
        );
        $ids = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $ids[] = (int) $row['entry_id'];
        }
        return $ids;
    }

    /** @return array{cases: int, classes: int} what was deleted */
    public function run(): array
    {
        $attachments = new AttachmentRepository($this->db, $this->irss);
        $attachments->purgePending();
        if (!(new \SchoolAdministration\Modules\Absent\Config\AbsentSettings())->keepOn()) {
            // switched off: only uploads of unsaved forms are removed
            return ['cases' => 0, 'classes' => 0];
        }
        $procedures = new ProcedureRepository($this->db);
        $cases = 0;
        foreach ($this->dueCases() as $id) {
            $attachments->deleteForCase($id);
            $procedures->deleteCase($id);
            $cases++;
        }
        $entries = new EntryRepository($this->db);
        $service = new EntryService($this->plugin, $entries);
        $classes = 0;
        foreach ($this->dueClasses() as $entryId) {
            $entry = $entries->get($entryId, $entries->objIdOf($entryId));
            if ($entry !== null && $entry->module === AbsentModule::ID) {
                // the whole class: procedures, files, students, access list and the entry
                $service->delete($entry, false);
                $classes++;
            }
        }
        return ['cases' => $cases, 'classes' => $classes];
    }
}
