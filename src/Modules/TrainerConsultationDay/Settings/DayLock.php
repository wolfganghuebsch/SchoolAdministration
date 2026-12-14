<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

/**
 * "Briefe sind versendet": once locked, the data, the field mapping, the
 * check decisions, the accounts and the letters of the consultation day
 * can no longer be changed (also no new start passwords by printing).
 * Final: for changes a new object is created (copy). Bookings, teams,
 * the reminder mail and its text stay possible. Own table, so saving the
 * day settings never touches it; a copy is never locked.
 */
final class DayLock
{
    private const TABLE = 'xsa_tcd_lock';

    /** Commands that change locked things => page shown instead. */
    public const BLOCKED = [
        // data
        'addSource' => 'sources', 'uploadSource' => 'sources', 'pickFiles' => 'sources', 'addFiles' => 'sources',
        'rereadSource' => 'sources', 'rereadAll' => 'sources', 'confirmDeleteSource' => 'sources', 'deleteSource' => 'sources',
        'checkSource' => 'sources', 'checkAll' => 'sources',
        // field mapping
        'saveMapping' => 'mapping', 'previewMapping' => 'mapping', 'confirmMapping' => 'mapping', 'loadPattern' => 'mapping',
        // check decisions
        'reviewSave' => 'findings', 'recordSave' => 'findings', 'recordSaveNext' => 'findings', 'saveList' => 'findings',
        'confirmApplyAll' => 'findings', 'applyAll' => 'findings', 'unignoreColumn' => 'findings', 'unignoreRow' => 'findings',
        'autoFixes' => 'findings', 'undoFinding' => 'findings', 'confirmSaveVersion' => 'findings', 'saveVersion' => 'findings',
        // access
        'saveBookingSetup' => 'bookingSetup', 'applyBookingSetup' => 'bookingSetup', 'deleteAccounts' => 'bookingSetup',
        'refreshAccounts' => 'bookingSetup', 'takeFoundAccounts' => 'bookingSetup', 'saveBookingAdvanced' => 'bookingSetup', 'confirmDeletePool' => 'bookingSetup',
        'deletePool' => 'bookingSetup',
        // letters
        'selectTemplate' => 'template', 'addTemplate' => 'template', 'uploadTemplate' => 'template', 'pickTemplateFile' => 'template',
        'addTemplateFile' => 'template', 'rereadTemplate' => 'template', 'confirmDeleteTemplate' => 'template', 'deleteTemplate' => 'template',
        'printLetters' => 'letters', 'printLettersDoc' => 'letters', 'reprintLetters' => 'letters',
        'confirmLockDay' => 'letters', 'lockDay' => 'letters',
        // date and times are in the letters
        'saveDay' => 'settings',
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

    /** Only when the entry itself is deleted. */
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
