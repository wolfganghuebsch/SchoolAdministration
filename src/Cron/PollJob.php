<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

use ILIAS\Cron\Schedule\CronJobScheduleType;
use SchoolAdministration\School\PollMailer;
use SchoolAdministration\School\PollRepository;

/**
 * Daily cron job of the polls of tab "Lehrkräfte" (user decision
 * 2026-12-17): the automatic reminder ("… Tage vorher", once per deadline,
 * only to who has not voted, from the account of the creator) and the
 * deletion "… Tage nach Ablauf" if the poll has such a period (empty:
 * never, deleted by hand).
 */
final class PollJob extends \ilCronJob
{
    public const ID = 'xsa_polls';

    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getTitle(): string
    {
        return $this->plugin->txt('cron_polls');
    }

    public function getDescription(): string
    {
        return $this->plugin->txt('cron_polls_info');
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
            $repo = new PollRepository($db);
            $mailer = new PollMailer($db, $this->plugin);
            $today = date('Y-m-d');
            $reminded = 0;
            $deleted = 0;
            foreach ($repo->all() as $poll) {
                if ($poll->deletionDue($today)) {
                    $repo->delete($poll->id);
                    $deleted++;
                    continue;
                }
                if (!$poll->reminderDue($today)) {
                    continue;
                }
                // once per deadline, also when everybody has voted already
                $repo->setReminded($poll->id);
                $refId = $this->refId($poll->objId);
                if ($refId === 0) {
                    continue;
                }
                $open = PollMailer::open($poll->participants(PollMailer::voters($db, $poll->objId, $refId)), $repo->answers($poll->id));
                if ($open !== [] && $mailer->send('remind', $poll->createdBy, $poll, $refId, $open) > 0) {
                    $reminded++;
                }
            }
            $result = new \ilCronJobResult();
            $result->setStatus($reminded + $deleted > 0 ? \ilCronJobResult::STATUS_OK : \ilCronJobResult::STATUS_NO_ACTION);
            $result->setMessage(sprintf($this->plugin->txt('cron_result_polls'), $reminded, $deleted));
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
