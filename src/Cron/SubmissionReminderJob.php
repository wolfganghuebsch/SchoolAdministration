<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\Submissions\Data\SubmissionRepository;
use SchoolAdministration\Modules\Submissions\SbmMailer;
use SchoolAdministration\Modules\Submissions\SubmissionsModule;
use SchoolAdministration\School\RecordEditor;

/**
 * Daily cron job of the module "Abgaben" (user decision 2026-12-17): every
 * "… Tage" until "Abgeben bis", the students who have not handed in (and
 * their parents if chosen) get a reminder from the account of the
 * creator, the sheet attached. Nothing while the module is off.
 */
final class SubmissionReminderJob extends \ilCronJob
{
    public const ID = 'xsa_sbm_reminders';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_sbm');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_sbm_info');
    }

    public function hasAutoActivation(): bool
    {
        return true;
    }

    public function hasFlexibleSchedule(): bool
    {
        return false;
    }

    public function getDefaultScheduleType(): CronJobScheduleType
    {
        return CronJobScheduleType::SCHEDULE_TYPE_DAILY;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return null;
    }

    public function run(): \ilCronJobResult
    {
        return CronRun::guard(self::ID, function (): \ilCronJobResult {
            global $DIC;
            $result = new \ilCronJobResult();
            if (!ModuleRegistry::isEnabled(SubmissionsModule::ID)) {
                $result->setStatus(\ilCronJobResult::STATUS_NO_ACTION);
                return $result;
            }
            $db = $DIC->database();
            $repo = new SubmissionRepository($db);
            $entries = new EntryRepository($db);
            $mailer = new SbmMailer($db, $this->plugin);
            $files = new ResourceFiles($DIC->resourceStorage());
            $today = date('Y-m-d');
            $sent = 0;
            foreach ($repo->all() as $s) {
                if (!$s->reminderDue($today)) {
                    continue;
                }
                $objId = $entries->objIdOf($s->entryId);
                $entry = $objId > 0 ? $entries->get($s->entryId, $objId) : null;
                $refId = $objId > 0 ? $this->refId($objId) : 0;
                // counted as reminded also if nobody is left: the next try comes after the interval
                $s->reminded = time();
                $repo->save($s);
                if ($entry === null || $entry->module !== SubmissionsModule::ID || $refId === 0) {
                    continue;
                }
                $editor = new RecordEditor($db, $objId, 0);
                $hasFile = $s->fileRid !== '' && $files->exists($s->fileRid);
                $mailed = $mailer->sendToOpen(
                    'remind',
                    $s->createdBy,
                    $entry->title,
                    $s,
                    $objId,
                    $refId,
                    $editor->students(),
                    $editor->map(),
                    $repo->columns($s->entryId),
                    $repo->ticks($s->entryId),
                    $repo->notes($s->entryId),
                    $hasFile ? $files->getFileName($s->fileRid) : '',
                    $hasFile ? $files->getContent($s->fileRid) : ''
                );
                if ($mailed !== null && $mailed['students'] + $mailed['parents'] > 0) {
                    $sent++;
                }
            }
            $result->setStatus($sent > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_sbm'), $sent));
            return $result;
        });
    }

    private function refId(int $objId): int
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (!\ilObject::_isInTrash((int) $refId)) {
                return (int) $refId;
            }
        }
        return 0;
    }
}
