<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Modules\TrainerConsultationDay\Data\SourceRepository;

/**
 * Data protection: uploaded data sources are deleted a configurable number
 * of days after the consultation day of their object. Objects without a
 * date are never touched.
 */
final class RetentionService
{
    public const DEFAULT_DAYS = 90;

    public function __construct(
        private readonly Settings $settings,
        private readonly \ilDBInterface $db
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->settings->getBool('retention_enabled', true);
    }

    public function getDays(): int
    {
        return $this->settings->getInt('retention_days', self::DEFAULT_DAYS);
    }

    public function save(bool $enabled, int $days): void
    {
        $this->settings->setBool('retention_enabled', $enabled);
        $this->settings->set('retention_days', (string) max(0, $days));
    }

    /**
     * Entries whose data sources are due for deletion (by the entry's date).
     *
     * @return list<array{entry_id: int, title: string, event_date: string, sources: int}>
     */
    public function getDueEntries(?\DateTimeImmutable $today = null): array
    {
        $limit = $this->limit($today);
        $set = $this->db->queryF(
            'SELECT e.id, o.title hub_title, e.title, e.event_date, COUNT(s.id) sources '
            . 'FROM xsa_entry e '
            . 'JOIN object_data o ON o.obj_id = e.obj_id '
            . 'JOIN xsa_tcd_source s ON s.entry_id = e.id '
            . 'WHERE e.event_date IS NOT NULL AND e.event_date < %s '
            . 'GROUP BY e.id, o.title, e.title, e.event_date ORDER BY e.event_date',
            ['date'],
            [$limit]
        );
        $due = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $due[] = [
                'entry_id' => (int) $row['id'],
                'title' => $row['hub_title'] . ' › ' . $row['title'],
                'event_date' => (string) $row['event_date'],
                'sources' => (int) $row['sources'],
            ];
        }
        return $due;
    }

    /** Entries with a date before this day are due. */
    private function limit(?\DateTimeImmutable $today = null): string
    {
        return ($today ?? new \DateTimeImmutable('today'))->modify('-' . $this->getDays() . ' days')->format('Y-m-d');
    }

    /** Deletes due data sources; returns the number of deleted sources. */
    public function run(): int
    {
        if (!$this->isEnabled()) {
            return 0;
        }
        $repo = new SourceRepository($this->db);
        $count = 0;
        foreach ($this->getDueEntries() as $object) {
            $repo->deleteByEntry($object['entry_id']);
            $count += $object['sources'];
        }
        // the "always ignore" list belongs to the deleted data too (also of
        // entries whose files were deleted before)
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_check_ignore WHERE entry_id IN '
            . '(SELECT id FROM xsa_entry WHERE event_date IS NOT NULL AND event_date < %s)',
            ['date'],
            [$this->limit()]
        );
        // and the list of missing data (hashes of the persons)
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_missing WHERE entry_id IN '
            . '(SELECT id FROM xsa_entry WHERE event_date IS NOT NULL AND event_date < %s)',
            ['date'],
            [$this->limit()]
        );
        return $count;
    }

    /** Status of the cron job, null if ILIAS has not registered it yet. */
    public function getCronStatus(string $jobId = \SchoolAdministration\Cron\DeleteSourcesJob::ID): ?array
    {
        $set = $this->db->queryF(
            'SELECT job_status, job_result_status, job_result_ts, job_result_message FROM cron_job WHERE job_id = %s',
            ['text'],
            [$jobId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ?: null;
    }
}
