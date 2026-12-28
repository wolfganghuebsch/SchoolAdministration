<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\AccountLinks;
use SchoolAdministration\School\PollTexts;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\School\Staff;

/**
 * Daily cron job of Schüler*innen › ILIAS-Konten (user decision
 * 2026-12-17): searches the chosen courses/groups of every object anew
 * and tells the class teachers by ILIAS mail when there is something new
 * to check (a new proposal, a confirmed account that left the course).
 * Nothing is confirmed automatically. The same hint is shown on the start
 * page of the object.
 */
final class AccountLinkJob extends \ilCronJob
{
    public const ID = 'xsa_accounts';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_accounts');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_accounts_info');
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
            $db = $DIC->database();
            $texts = new PollTexts($db, $this->plugin);
            $told = 0;
            foreach (AccountLinks::objectsWithSources($db) as $objId) {
                $refId = $this->refId($objId);
                if ($refId === 0 || \SchoolAdministration\Demo\Demo::isDemo($objId)) {
                    continue;
                }
                $links = new AccountLinks($db, $objId);
                $editor = new RecordEditor($db, $objId, 0);
                $links->sync($editor->students(), $editor->map());
                $open = $links->openKeys();
                $new = array_diff($open, $links->notified());
                $links->setNotified($open);
                if ($new === []) {
                    continue;
                }
                $logins = [];
                $teachers = Staff::classTeachers($objId);
                if ($teachers === []) {
                    $teachers = [(int) \ilObject::_lookupOwner($objId)];
                }
                foreach ($teachers as $usrId) {
                    $login = (string) \ilObjUser::_lookupLogin($usrId);
                    if ($login !== '' && $DIC->access()->checkAccessOfUser($usrId, 'write', '', $refId)) {
                        $logins[] = $login;
                    }
                }
                if ($logins === []) {
                    continue;
                }
                \SchoolAdministration\Config\PublicLinks::ensureHttpPath();
                $values = [
                    'Klasse' => \ilObjSchoolAdministration::lookupClassTitle($objId),
                    'Anzahl' => (string) count($open),
                    'Link' => \ilLink::_getStaticLink($refId, 'xsa'),
                ];
                // system mail (no person sends it); never a student's name
                (new \ilMail(ANONYMOUS_USER_ID))->enqueue(
                    implode(',', $logins),
                    '',
                    '',
                    TextBlocks::fill($texts->get('mail_accounts_subject'), $values),
                    TextBlocks::fill($texts->get('mail_accounts_body'), $values),
                    []
                );
                $told++;
            }
            $result = new \ilCronJobResult();
            $result->setStatus($told > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_accounts'), $told));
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
