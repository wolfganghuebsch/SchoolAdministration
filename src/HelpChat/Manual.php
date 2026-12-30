<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

/**
 * A manual to answer from: a package of the help of ILIAS (OnlineHelp) or a
 * learning module of the repository the administration chooses. Only reads
 * its pages.
 */
final class Manual
{
    /** Long pages in pieces, so that the right part of them is found. */
    private const PIECE = 1800;
    private const MAX_PAGES = 150;
    /** A word in the title of a page counts like so many in its text. */
    private const TITLE = 3;

    /** @param int $refId 0 = a package of the help of ILIAS, which is not in the repository */
    private function __construct(private readonly \ilDBInterface $db, private readonly int $objId, private readonly int $refId)
    {
    }

    public static function inRepository(\ilDBInterface $db, int $refId): self
    {
        return new self($db, $refId > 0 ? \ilObject::_lookupObjId($refId) : 0, $refId);
    }

    public static function ofIlias(\ilDBInterface $db, int $objId): self
    {
        return new self($db, $objId, 0);
    }

    public function exists(): bool
    {
        return $this->objId > 0 && \ilObject::_lookupType($this->objId) === 'lm' && ($this->refId === 0 || !\ilObject::_isInTrash($this->refId));
    }

    public function title(): string
    {
        return $this->exists() ? \ilObject::_lookupTitle($this->objId) : '';
    }

    public function mayRead(int $userId): bool
    {
        global $DIC;
        return $this->exists() && ($this->refId === 0 || $DIC->access()->checkAccessOfUser($userId, 'read', '', $this->refId));
    }

    /**
     * Pages with one of the words, the most fitting ones first: the help of
     * ILIAS has far more pages than are read.
     *
     * @param list<string> $stems
     * @return array{passages: list<Passage>, others: int} others: pages without any of them
     */
    public function passages(array $stems): array
    {
        if ($stems === [] || !$this->exists()) {
            return ['passages' => [], 'others' => 0];
        }
        $from = " FROM page_object p JOIN lm_data d ON d.obj_id = p.page_id AND d.type = 'pg'"
            . " WHERE p.parent_type = 'lm' AND p.active = 1 AND p.lang = '-' AND p.parent_id = " . $this->db->quote($this->objId, 'integer');
        $hits = [];
        $counts = [];
        foreach ($stems as $i => $stem) {
            $hits[$i] = [$this->db->like('p.content', 'text', '%' . $stem . '%'), $this->db->like('d.title', 'text', '%' . $stem . '%')];
            $counts[] = 'SUM(CASE WHEN ' . implode(' OR ', $hits[$i]) . ' THEN 1 ELSE 0 END) n' . $i;
        }
        $count = $this->db->fetchAssoc($this->db->query('SELECT COUNT(*) n, ' . implode(', ', $counts) . $from)) ?? [];
        $total = (int) ($count['n'] ?? 0);
        $score = [];
        foreach ($hits as $i => [$text, $title]) {
            // rare words say more
            $rare = sprintf('%.3F', log(1 + $total / max(1, (int) ($count['n' . $i] ?? 0))));
            $score[] = 'CASE WHEN ' . $text . ' THEN ' . $rare . ' ELSE 0 END + CASE WHEN ' . $title . ' THEN ' . self::TITLE . ' * ' . $rare . ' ELSE 0 END';
        }
        $this->db->setLimit(self::MAX_PAGES, 0);
        $set = $this->db->query('SELECT p.page_id, p.content, d.title, ' . implode(' + ', $score) . ' AS score' . $from
            . ' AND (' . implode(' OR ', array_merge(...$hits)) . ') ORDER BY score DESC, p.page_id');
        $found = [];
        $texts = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $found[] = (int) $row['page_id'];
            array_push($texts, (string) $row['title'], self::plain((string) $row['content']));
        }
        if ($this->refId === 0) {
            $texts = OnlineHelp::withMenuNames($texts);
        }
        $passages = [];
        $source = $this->title();
        foreach ($found as $i => $pageId) {
            $url = $this->refId === 0 ? OnlineHelp::LINK . $pageId : \ilLink::_getLink(null, 'pg', [], $pageId . '_' . $this->refId);
            foreach (self::pieces($texts[2 * $i + 1]) as $piece) {
                $passages[] = new Passage($source, str_replace('**', '', $texts[2 * $i]), $piece, $url);
            }
        }
        return ['passages' => $passages, 'others' => max(0, $total - count($found))];
    }

    /** Text of a page of the ILIAS page editor, a line for each paragraph, list entry and cell. */
    public static function plain(string $xml): string
    {
        $xml = (string) preg_replace('~<(?:br|/Paragraph|/SimpleListItem|/ListItem|/TableData|/Caption)\b[^>]*>~i', "\n", $xml);
        $text = html_entity_decode(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // marks of the editor such as [str]…[/str] and [iln page="12"]…[/iln]
        $text = (string) preg_replace('~\[/?(?:str|emp|imp|com|quot|acc|code|sup|sub|marked|iln|xln|fn|kw|tex|xlink)\b[^\]]*\]~i', '', $text);
        $lines = array_filter(array_map(static fn(string $l): string => trim((string) preg_replace('/[\p{Zs}\t]+/u', ' ', $l)), preg_split('/\R/u', $text) ?: []), static fn(string $l): bool => $l !== '');
        return implode("\n", $lines);
    }

    /** @return list<string> */
    public static function pieces(string $text): array
    {
        $pieces = [];
        $piece = '';
        foreach (explode("\n", $text) as $line) {
            $line = mb_strcut($line, 0, self::PIECE);
            if ($piece !== '' && strlen($piece) + strlen($line) >= self::PIECE) {
                $pieces[] = $piece;
                $piece = '';
            }
            $piece .= ($piece !== '' ? "\n" : '') . $line;
        }
        return $piece !== '' ? [...$pieces, $piece] : $pieces;
    }
}
