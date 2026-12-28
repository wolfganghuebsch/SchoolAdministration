<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Data;

/**
 * The text blocks of the letter (address words, salutations, reference
 * suffix, crosses, subject list). Default from the language file
 * ("pr_tb_<key>") until the administration changes it; "reset" brings it
 * back (table xsa_pr_text_block).
 */
final class PrTexts
{
    private const TABLE = 'xsa_pr_text_block';

    public const KEYS = [
        'addr_male', 'addr_female', 'addr_family', 'addr_neutral',
        'sal_male', 'sal_female', 'sal_family', 'sal_neutral', 'sal_noname_parents', 'sal_noname',
        'reference_suffix', 'cross_on', 'cross_off', 'subjects_and',
    ];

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
        $text = $this->plugin->txt('pr_tb_' . $key);
        // an empty default (e.g. neutral address word) comes back from ILIAS as "-<prefix>_pr_tb_<key>-"
        return preg_match('/^-.*pr_tb_' . preg_quote($key, '/') . '-$/', $text) === 1 ? '' : $text;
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
