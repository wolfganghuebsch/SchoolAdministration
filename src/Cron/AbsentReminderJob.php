<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\Absent\AbsentModule;
use SchoolAdministration\Modules\Absent\ClassAccess;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\Modules\Absent\Data\ClassRepository;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\Modules\Absent\Procedure\Procedure;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
use SchoolAdministration\Modules\Absent\Procedure\ReminderCounter;

/**
 * Daily cron job of the Absentismus module: reminds the people on the
 * access list of a class (with reminders on) of letters still in draft and
 * of procedures whose next step is due. One ILIAS mail per class and kind
 * with the class, a count and a link, never a student; repeated at the
 * earliest after the person's reminder interval. Access (write on the hub
 * and the class check) is checked again before every mail.
 */
final class AbsentReminderJob extends \ilCronJob
{
    public const ID = 'xsa_abs_reminders';
    private const LOG = 'xsa_abs_reminder';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_abs_reminders');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_abs_reminders_info');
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
            $result = new \ilCronJobResult();
            $settings = new AbsentSettings();
            // no reminders while the module is switched off
            if (!$settings->cronOn() || !\SchoolAdministration\Module\ModuleRegistry::isEnabled(AbsentModule::ID)) {
                $result->setStatus(\ilCronJobResult::STATUS_NO_ACTION);
                $result->setMessage($this->plugin->txt('cron_result_abs_off'));
                return $result;
            }
            $sent = $this->remind($settings);
            $result->setStatus($sent > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_abs_sent'), $sent));
            return $result;
        });
    }

    private function remind(AbsentSettings $settings): int
    {
        global $DIC;
        $db = $DIC->database();
        $classes = new ClassRepository($db);
        $classAccess = new ClassAccess($classes, $DIC->rbac()->review(), $settings);
        $procedures = new ProcedureRepository($db);
        $stages = new StageRepository($db);
        $entries = new EntryRepository($db);
        $blocks = new TextBlocks($db, $this->plugin);
        $today = new \DateTimeImmutable('today');
        $stageDays = static fn(int $id): int => $stages->get($id)?->nextDays ?? 0;
        $sent = 0;
        $set = $db->query('SELECT entry_id FROM xsa_abs_class');
        while ($row = $db->fetchAssoc($set)) {
            $entryId = (int) $row['entry_id'];
            $entry = $entries->get($entryId, $entries->objIdOf($entryId));
            $refId = $entry !== null && $entry->module === AbsentModule::ID ? $this->refId($entry->objId) : 0;
            if ($refId === 0 || \SchoolAdministration\Demo\Demo::isDemo($entry->objId)) {
                continue;
            }
            $running = $procedures->running($entryId);
            // vocational school: no steps, the reminder asks for a further letter to the company
            $further = !\SchoolAdministration\School\FullTime::isFullTime($db, $entry->objId);
            // paused procedures: no step reminders, but their follow-up
            $open = array_map(static fn(Procedure $p): array => $procedures->letters($p), array_values(array_filter($running, static fn(Procedure $p): bool => $p->status === Procedure::OPEN)));
            $resubmit = count(array_filter($running, static fn(Procedure $p): bool => $p->resubmitDue($today)));
            if ($open === [] && $resubmit === 0) {
                continue;
            }
            $recipients = $classes->access($entryId);
            // central rights: the class teachers of the Kollegium too (own settings if they saved any)
            $central = new \SchoolAdministration\Modules\Absent\CentralAccess($db);
            if ($central->isSetUp($entryId)) {
                foreach ($central->classTeachers($entryId) as $teacherId) {
                    $recipients[$teacherId] ??= ['reminders' => true, 'draft_days' => 0, 'next_days' => 0];
                }
            }
            foreach ($recipients as $userId => $own) {
                if (!$own['reminders'] || \ilObjUser::_lookupLogin($userId) === ''
                    || !$DIC->access()->checkAccessOfUser($userId, 'write', '', $refId)
                    || !$classAccess->mayAccess($entryId, $userId)) {
                    continue;
                }
                $interval = $own['draft_days'] > 0 ? $own['draft_days'] : $settings->draftDays();
                // "next step due" like the start page: the step's days, else the school default
                $counts = ReminderCounter::count($open, $today, $interval, $settings->nextDays(), $stageDays)
                    + ['resubmit' => $resubmit];
                foreach ($counts as $kind => $count) {
                    // calendar days: a run a few minutes earlier than yesterday does not skip a day
                    if ($count > 0 && $this->lastSent($entryId, $userId, $kind) < $today->modify('-' . max(0, $interval - 1) . ' days')->getTimestamp()
                        && $this->mail($userId, $kind === 'next' && $further ? 'further' : $kind, \ilObjSchoolAdministration::lookupClassTitle($entry->objId), $count, $refId, $blocks)) {
                        $this->markSent($entryId, $userId, $kind);
                        $sent++;
                    }
                }
            }
        }
        return $sent;
    }

    private function mail(int $userId, string $kind, string $class, int $count, int $refId, TextBlocks $blocks): bool
    {
        \SchoolAdministration\Config\PublicLinks::ensureHttpPath();
        $values = ['Klasse' => $class, 'Anzahl' => (string) $count, 'Link' => \ilLink::_getStaticLink($refId, 'xsa')];
        $errors = (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
            (string) \ilObjUser::_lookupLogin($userId),
            '',
            '',
            TextBlocks::fill($blocks->get('mail_' . $kind . '_subject'), $values),
            TextBlocks::fill($blocks->get('mail_' . $kind . '_body'), $values),
            []
        );
        return $errors === [];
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

    private function lastSent(int $entryId, int $userId, string $kind): int
    {
        global $DIC;
        $set = $DIC->database()->queryF(
            'SELECT last_sent FROM ' . self::LOG . ' WHERE entry_id = %s AND usr_id = %s AND kind = %s',
            ['integer', 'integer', 'text'],
            [$entryId, $userId, $kind]
        );
        $row = $DIC->database()->fetchAssoc($set);
        return $row ? (int) $row['last_sent'] : 0;
    }

    private function markSent(int $entryId, int $userId, string $kind): void
    {
        global $DIC;
        $DIC->database()->replace(
            self::LOG,
            ['entry_id' => ['integer', $entryId], 'usr_id' => ['integer', $userId], 'kind' => ['text', $kind]],
            ['last_sent' => ['integer', time()]]
        );
    }
}
