<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * "Als verschickt markieren": once locked, nothing of the consultation day
 * can be changed (date, times, teams, data, access, letters, mails; also no
 * new start passwords by printing). Only the rooms and the description stay
 * open; booking and the reminder mail with its text go on. "Versand
 * annullieren" (annul) makes everything changeable again (user decision
 * 2026-12-26). Own table, so saving the day settings never touches it; a
 * copy is never locked.
 */
final class DayLock
{
    private const TABLE = 'xsa_tcd_lock';

    /** Commands that change locked things => page shown instead. */
    public const BLOCKED = [
        // data
        'saveLetterGroup' => 'sources',
        // merge fields
        'saveMapping' => 'mapping', 'previewMapping' => 'mapping', 'confirmMapping' => 'mapping',
        // access
        'saveBookingSetup' => 'bookingSetup', 'previewBookingSetup' => 'bookingSetup', 'applyBookingSetup' => 'bookingSetup', 'deleteAccounts' => 'bookingSetup',
        'refreshAccounts' => 'bookingSetup', 'takeFoundAccounts' => 'bookingSetup', 'saveBookingAdvanced' => 'bookingAdvanced',
        'confirmDeletePool' => 'bookingAdvanced', 'deletePool' => 'bookingAdvanced',
        // letters
        'selectTemplate' => 'template', 'addTemplate' => 'template', 'uploadTemplate' => 'template', 'pickTemplateFile' => 'template',
        'addTemplateFile' => 'template', 'rereadTemplate' => 'template', 'confirmDeleteTemplate' => 'template', 'deleteTemplate' => 'template',
        'printLetters' => 'letters', 'createMissingAccess' => 'letters', 'printLettersDoc' => 'letters', 'reprintLetters' => 'letters',
        'confirmLockDay' => 'letters', 'lockDay' => 'letters',
        // invitation by e-mail (sending sets new start passwords)
        'saveInviteText' => 'inviteText', 'previewInviteText' => 'inviteText', 'inviteConfirm' => 'invite', 'inviteSend' => 'invite',
        // date, times and teams (only the rooms stay open: saveRooms)
        'saveDay' => 'settings', 'saveTeam' => 'settings', 'saveTeams' => 'settings', 'saveTeamsNext' => 'settings', 'saveTeamsClasses' => 'settings', 'addTeam' => 'settings',
        'confirmDeleteTeam' => 'settings', 'deleteTeam' => 'settings',
        // other classes of the day
        'dayClasses' => 'settings', 'askClasses' => 'settings', 'askClassAgain' => 'settings', 'confirmDropClass' => 'settings', 'dropClass' => 'settings',
        // finer settings
        'saveMail' => 'mail', 'saveClasses' => 'classes', 'editClass' => 'classes', 'saveClass' => 'classes',
    ];

    /** Row actions of the account list that stay possible. */
    public const ACCOUNT_ACTIONS_ALLOWED = ['mail'];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    public static function blockedPage(string $command): ?string
    {
        return self::BLOCKED[$command] ?? null;
    }

    /** @return array{at: int, by: int}|null */
    public function get(int $entryId): ?array
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return null;
        }
        $set = $this->db->queryF('SELECT locked_at, locked_by FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $this->db->fetchAssoc($set);
        return $row ? ['at' => (int) $row['locked_at'], 'by' => (int) $row['locked_by']] : null;
    }

    public function isLocked(int $entryId): bool
    {
        return $this->get($entryId) !== null;
    }

    public function lock(int $entryId, int $usrId): void
    {
        if (!$this->isLocked($entryId)) {
            $this->db->insert(self::TABLE, [
                'entry_id' => ['integer', $entryId],
                'locked_at' => ['integer', time()],
                'locked_by' => ['integer', $usrId],
            ]);
        }
    }

    /**
     * "Versand annullieren": everything can be changed again and nothing
     * counts as sent, also no single invitation by e-mail.
     */
    public function annul(int $entryId): void
    {
        $this->delete($entryId);
        (new InvitationLog($this->db))->delete($entryId);
    }

    /** Only the lock; used by annul() and when the entry itself is deleted. */
    public function delete(int $entryId): void
    {
        if ($this->db->tableExists(self::TABLE)) {
            $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        }
    }

    public static function lockedQuietly(int $entryId): bool
    {
        global $DIC;
        return (new self($DIC->database()))->isLocked($entryId);
    }
}
