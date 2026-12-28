<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

use SchoolAdministration\Modules\Absent\Data\Stage;

/**
 * The absence letters offered for one student in "Brief schreiben" (user
 * decision 2026-12-27): every letter step of the Bildungsgang for the age
 * of the student, with its state in the running procedure.
 */
final class LetterOffers
{
    /** Not written yet. */
    public const FRESH = 'fresh';
    /** Written, not marked as sent: goes on with it. */
    public const DRAFT = 'draft';
    /** Sent: shows it. */
    public const SENT = 'sent';
    /** Sent, and the same letter can be written again (vocational school, no steps). */
    public const AGAIN = 'again';

    /**
     * @param list<Stage>           $stages  steps of the programme for the age group
     * @param list<ProcedureLetter> $letters of the running procedure, oldest first
     * @param int                   $next    step suggested by the procedure, 0 without a running one
     * @return list<array{stage: Stage, state: string, letter: ?ProcedureLetter, next: bool}>
     */
    public static function of(array $stages, array $letters, int $next, bool $again): array
    {
        $offers = [];
        foreach ($stages as $stage) {
            if (!$stage->isLetter()) {
                continue;
            }
            $last = null;
            foreach ($letters as $l) {
                if ($l->isLetter() && $l->stageId === $stage->id && $l->status !== ProcedureLetter::CANCELLED) {
                    $last = $l;
                }
            }
            $state = match (true) {
                $last === null => self::FRESH,
                $last->status === ProcedureLetter::DRAFT => self::DRAFT,
                $again => self::AGAIN,
                default => self::SENT,
            };
            $offers[] = ['stage' => $stage, 'state' => $state, 'letter' => $last, 'next' => $state === self::FRESH && $stage->id === $next];
        }
        return $offers;
    }

    /**
     * The next step: one after the last entry of the same group, else the
     * last one of the list; 0 without steps.
     *
     * @param list<Stage>           $stages of the group
     * @param list<ProcedureLetter> $letters
     */
    public static function next(array $stages, array $letters, string $group): int
    {
        $done = 0;
        foreach ($letters as $l) {
            if ($l->group === $group && $l->status !== ProcedureLetter::CANCELLED) {
                $done = max($done, $l->position);
            }
        }
        foreach ($stages as $stage) {
            if ($stage->position > $done) {
                return $stage->id;
            }
        }
        return $stages !== [] ? $stages[count($stages) - 1]->id : 0;
    }
}
