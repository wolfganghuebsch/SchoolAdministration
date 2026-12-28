<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/**
 * What a reminder of one class counts (only numbers, never a student):
 * letters still in draft for at least the reminder interval, and running
 * procedures whose next step is due (sent + days of the step, else the
 * default). Notes and cancelled letters never count as the last step.
 */
final class ReminderCounter
{
    /**
     * @param list<list<ProcedureLetter>> $procedures the entries of each running procedure
     * @param callable(int): int $stageDays days of a step until the next one (0 = default)
     * @return array{draft: int, next: int}
     */
    public static function count(array $procedures, \DateTimeImmutable $today, int $draftDays, int $nextDays, callable $stageDays): array
    {
        $drafts = 0;
        $next = 0;
        $draftLimit = $today->modify('-' . max(1, $draftDays) . ' days')->getTimestamp();
        foreach ($procedures as $entries) {
            foreach ($entries as $e) {
                if ($e->isLetter() && $e->status === ProcedureLetter::DRAFT && $e->created > 0 && $e->created <= $draftLimit) {
                    $drafts++;
                }
            }
            $last = ProcedureLetter::lastStep($entries);
            $sent = $last?->status === ProcedureLetter::SENT ? $last->sentDay() : null;
            if ($sent !== null) {
                $days = $stageDays($last->stageId);
                if ($sent->modify('+' . ($days > 0 ? $days : max(1, $nextDays)) . ' days') <= $today) {
                    $next++;
                }
            }
        }
        return ['draft' => $drafts, 'next' => $next];
    }

    /**
     * What is to do now, as on the start page of the class: procedures whose
     * last step is a letter not sent, and those without a step yet or whose
     * next step is due.
     *
     * @param list<list<ProcedureLetter>> $procedures the entries of each open procedure (not the resting ones)
     * @param callable(int): int $stageDays days of a step until the next one (0 = default)
     * @return array{draft: int, next: int}
     */
    public static function openSteps(array $procedures, \DateTimeImmutable $today, int $nextDays, callable $stageDays): array
    {
        $counts = ['draft' => 0, 'next' => 0];
        foreach ($procedures as $entries) {
            $last = ProcedureLetter::lastStep($entries);
            if ($last?->status === ProcedureLetter::DRAFT) {
                $counts['draft']++;
                continue;
            }
            $sent = $last?->sentDay();
            $days = $last !== null ? $stageDays($last->stageId) : 0;
            if ($last === null || ($sent !== null && $sent->modify('+' . ($days > 0 ? $days : $nextDays) . ' days') <= $today)) {
                $counts['next']++;
            }
        }
        return $counts;
    }
}
