<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

/**
 * The mail texts of the object shared by all modules (Administration › General › Mailtexte): polls (invitation, reminder), the check of the ILIAS accounts and the reminder of an appointment (tab "Termine"), to-dos, and the answer to a message ("Feedback"). The default comes
 * from the language file ("poll_tb_<key>") until the administration changes
 * it; "reset to default" deletes the saved text again. Placeholders like
 * {Titel} are filled with Absent\Data\TextBlocks::fill().
 */
final class PollTexts
{
    private const TABLE = 'xsa_poll_text';

    public const KEYS = [
        'mail_invite_subject', 'mail_invite_body',
        'mail_remind_subject', 'mail_remind_body',
        'mail_accounts_subject', 'mail_accounts_body',
        'mail_event_subject', 'mail_event_body',
        'mail_todo_subject', 'mail_todo_body',
        'mail_todo_remind_subject', 'mail_todo_remind_body',
        'mail_feedback_subject', 'mail_feedback_body',
        'mail_feedback_new_subject', 'mail_feedback_new_body',
    ];

    public const MULTILINE = ['mail_invite_body', 'mail_remind_body', 'mail_accounts_body', 'mail_event_body', 'mail_todo_body', 'mail_todo_remind_body', 'mail_feedback_body', 'mail_feedback_new_body'];

    /** @var array<string, string>|null */
    private ?array $saved = null;

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
    }

    public function get(string $key): string
    {
        return $this->saved()[$key] ?? $this->defaultText($key);
    }

    public function isChanged(string $key): bool
    {
        return array_key_exists($key, $this->saved());
    }

    public function defaultText(string $key): string
    {
        // "\n" in the language file is a line break
        return str_replace('\n', "\n", $this->plugin->txt('poll_tb_' . $key));
    }

    public function set(string $key, string $text): void
    {
        if (!in_array($key, self::KEYS, true)) {
            return;
        }
        $this->db->replace(self::TABLE, ['block_key' => ['text', $key]], ['content' => ['clob', $text]]);
        $this->saved = null;
    }

    public function reset(string $key): void
    {
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE block_key = %s', ['text'], [$key]);
        $this->saved = null;
    }

    /** @return array<string, string> */
    private function saved(): array
    {
        if ($this->saved === null) {
            $this->saved = [];
            $set = $this->db->query('SELECT block_key, content FROM ' . self::TABLE);
            while ($row = $this->db->fetchAssoc($set)) {
                $this->saved[(string) $row['block_key']] = (string) $row['content'];
            }
        }
        return $this->saved;
    }
}
