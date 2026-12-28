<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Every text of the module that ends up in a letter or a mail. The default
 * comes from the language file ("abs_tb_<key>") until the administration
 * changes it; "reset to default" deletes the saved text again.
 */
final class TextBlocks
{
    private const TABLE = 'xsa_abs_text_block';

    /** Keys in display order, grouped: address words, salutations, letter texts, mails. */
    public const KEYS = [
        'addr_male', 'addr_female', 'addr_family', 'addr_neutral',
        'sal_male', 'sal_female', 'sal_family', 'sal_neutral', 'sal_noname_parents', 'sal_noname',
        'addr_company_contact', 'sal_company',
        // free letter: grey words where subject and text belong
        'hint_subject', 'hint_body',
        'reference_suffix', 'partial_heading',
        // words that depend on the student's gender (fields «Schueler_in», «er_sie» …)
        'g_noun_male', 'g_noun_female', 'g_noun_neutral', 'g_noun_cap_male', 'g_noun_cap_female', 'g_noun_cap_neutral',
        'g_er_male', 'g_er_female', 'g_er_neutral', 'g_er_cap_male', 'g_er_cap_female', 'g_er_cap_neutral',
        'g_sein_male', 'g_sein_female', 'g_sein_neutral', 'g_seine_male', 'g_seine_female', 'g_seine_neutral',
        'g_ihm_male', 'g_ihm_female', 'g_ihm_neutral', 'g_ihn_male', 'g_ihn_female', 'g_ihn_neutral',
        'mail_draft_subject', 'mail_draft_body',
        'mail_next_subject', 'mail_next_body',
        // vocational school: no steps, only a further letter to the company
        'mail_further_subject', 'mail_further_body',
        'mail_resubmit_subject', 'mail_resubmit_body',
    ];

    /** Keys whose text may have several lines. */
    public const MULTILINE = ['mail_draft_body', 'mail_next_body', 'mail_further_body', 'mail_resubmit_body'];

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
        $text = $this->plugin->txt('abs_tb_' . $key);
        // an empty default (e.g. no address word for "diverse") comes back as "-<module>_<key>-"
        if (str_starts_with($text, '-') && str_ends_with($text, 'abs_tb_' . $key . '-')) {
            return '';
        }
        // "\n" in the language file is a line break
        return str_replace('\n', "\n", $text);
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

    /**
     * Fills "{Name}" placeholders; one without a value stays empty.
     *
     * @param array<string, string> $values placeholder name => value
     */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{([A-Za-zÄÖÜäöüß_]+)\}/u', static fn(array $m): string
            => (string) ($values[$m[1]] ?? ''), $text);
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
