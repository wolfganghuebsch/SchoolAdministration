<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Data;

/**
 * Mail texts of the module "Abgaben" (Administration › Modules › Abgaben ›
 * Mailtexte): the message when a submission is announced and the reminder.
 * The default comes from the language file ("sbm_tb_<key>") until the
 * administration changes it.
 */
final class SbmTexts
{
    private const TABLE = 'xsa_sbm_text';

    public const KEYS = [
        'mail_new_subject', 'mail_new_body',
        'mail_remind_subject', 'mail_remind_body',
    ];

    public const MULTILINE = ['mail_new_body', 'mail_remind_body'];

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
        return str_replace('\n', "\n", $this->plugin->txt('sbm_tb_' . $key));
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
