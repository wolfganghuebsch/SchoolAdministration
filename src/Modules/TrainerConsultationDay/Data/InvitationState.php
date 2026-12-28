<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Modules\TrainerConsultationDay\Booking\CodeSync;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DayLock;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettingsRepository;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\InvitationLog;
use SchoolAdministration\Recipients\RecipientGrouper;

/**
 * Are the invitations of a day sent? Marked by hand ("Briefe sind
 * versendet") or, by e-mail, sent to everyone (user decision 2026-12-25).
 */
final class InvitationState
{
    private const SENT = ['folder_sent_at', 'folder_sent_mail'];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return array{0: int, 1: int} invitations sent by e-mail, all invitations */
    public function invited(int $entryId): array
    {
        $sources = new SourceRepository($this->db);
        $recipients = (new RecipientGrouper())->group($sources->getTrainees($entryId), $sources->getGroupColumn($entryId));
        $log = (new InvitationLog($this->db))->get($entryId);
        $sent = array_filter(array_keys($recipients), static fn($key): bool => isset($log[InvitationLog::hash(CodeSync::storedKey((string) $key))]));
        return [count($sent), count($recipients)];
    }

    /** Every invitation of the day went out by e-mail. */
    public static function allSent(int $sent, int $total): bool
    {
        return $total > 0 && $sent >= $total;
    }

    /** One short text for the folder and the tab "Übersicht". */
    public function text(int $entryId, \ilPlugin $plugin): string
    {
        [$key, $values] = $this->state($entryId);
        return vsprintf($plugin->txt($key), $values);
    }

    /** Nothing left to send: marked by hand, or by e-mail sent to everyone. */
    public function isSent(int $entryId): bool
    {
        return in_array($this->state($entryId)[0], self::SENT, true);
    }

    /** @return array{0: string, 1: list<string|int>} */
    private function state(int $entryId): array
    {
        $lock = (new DayLock($this->db))->get($entryId);
        [$sent, $total] = $lock === null && (new DaySettingsRepository($this->db))->get($entryId)->byMail()
            ? $this->invited($entryId)
            : [0, 0];
        return self::describe($lock['at'] ?? null, $sent, $total);
    }

    /** @return array{0: string, 1: list<string|int>} language variable and its values */
    public static function describe(?int $lockedAt, int $sent, int $total): array
    {
        return match (true) {
            $lockedAt !== null => ['folder_sent_at', [date('d.m.Y', $lockedAt)]],
            $sent === 0 => ['folder_sent_not', []],
            $sent >= $total => ['folder_sent_mail', []],
            default => ['folder_sent_part', [$sent, $total]],
        };
    }
}
