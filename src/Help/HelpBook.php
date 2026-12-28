<?php

declare(strict_types=1);

namespace SchoolAdministration\Help;

/**
 * The help and the example scenarios (user message 2026-12-28), read from
 * resources/help/<book>_<language>.txt. The files are plain text:
 *
 *   = Heading                      group in the list of topics ("= Heading | admin": only in the administration)
 *   # id | Title | module          a topic; "module" only if it belongs to one
 *   ## Title | key key             a section and the pages it explains (see PageHelp)
 *   1. text                        numbered steps
 *   - text                         list
 *   ! text                         "Gut zu wissen"
 *   [file.webp] text               picture of resources/help/img/<language>/ with its description
 *   **bold**                       names of buttons and tabs
 *
 * Everything else is a paragraph. Names of the plugin only as {NAME}.
 */
final class HelpBook
{
    public const HELP = 'help';
    public const SCENARIOS = 'scenarios';

    /** @param list<HelpTopic> $topics */
    public function __construct(public readonly array $topics)
    {
    }

    /** @param \Closure(string): string|null $fill puts in the name of the plugin */
    public static function load(string $book, string $lang, ?\Closure $fill = null): self
    {
        $dir = dirname(__DIR__, 2) . '/resources/help/';
        $text = (string) @file_get_contents($dir . $book . '_' . ($lang === 'de' ? 'de' : 'en') . '.txt');
        return self::parse($fill !== null ? $fill($text) : $text);
    }

    public static function parse(string $text): self
    {
        $topics = [];
        $group = '';
        $admin = false;
        $topic = null;
        $sections = [];
        $section = null;
        $endSection = static function () use (&$sections, &$section): void {
            if ($section !== null && ($section['title'] !== '' || $section['blocks'] !== [])) {
                $id = $section['title'] === '' ? '' : 's' . count(array_filter($sections, static fn(HelpSection $s): bool => $s->title !== '')) + 1;
                $sections[] = new HelpSection($id, $section['title'], $section['keys'], $section['blocks']);
            }
            $section = null;
        };
        $endTopic = static function () use (&$topics, &$topic, &$sections, $endSection): void {
            $endSection();
            if ($topic !== null) {
                $topics[] = new HelpTopic($topic[0], $topic[1], $topic[2], $topic[3], $topic[4], $sections);
            }
            $topic = null;
            $sections = [];
        };
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '= ')) {
                $endTopic();
                [$group, $flag] = self::cells(substr($line, 2), 2);
                $admin = $flag === 'admin';
            } elseif (str_starts_with($line, '# ')) {
                $endTopic();
                [$id, $title, $module] = self::cells(substr($line, 2), 3);
                $topic = [$id, $title, $group, $admin, $module];
                $section = ['title' => '', 'keys' => [], 'blocks' => []];
            } elseif (str_starts_with($line, '## ')) {
                $endSection();
                [$title, $keys] = self::cells(substr($line, 3), 2);
                $section = ['title' => $title, 'keys' => $keys === '' ? [] : (preg_split('/\s+/', $keys) ?: []), 'blocks' => []];
            } elseif ($section !== null) {
                self::add($section['blocks'], $line);
            }
        }
        $endTopic();
        return new self($topics);
    }

    /** @return list<string> */
    private static function cells(string $line, int $count): array
    {
        return array_pad(array_map(trim(...), explode('|', $line, $count)), $count, '');
    }

    /** @param list<array<string, mixed>> $blocks */
    private static function add(array &$blocks, string $line): void
    {
        [$type, $text] = match (true) {
            preg_match('/^\d+\. (.+)$/u', $line, $m) === 1 => ['steps', $m[1]],
            str_starts_with($line, '- ') => ['list', substr($line, 2)],
            str_starts_with($line, '! ') => ['note', substr($line, 2)],
            preg_match('/^\[([a-z0-9-]+\.webp)\] (.+)$/u', $line, $m) === 1 => ['image', $m[2]],
            default => ['text', $line],
        };
        $last = array_key_last($blocks);
        if (($type === 'steps' || $type === 'list') && $last !== null && $blocks[$last]['type'] === $type) {
            $blocks[$last]['items'][] = $text;
            return;
        }
        $blocks[] = match ($type) {
            'steps', 'list' => ['type' => $type, 'items' => [$text]],
            'image' => ['type' => $type, 'text' => $text, 'file' => $m[1]],
            default => ['type' => $type, 'text' => $text],
        };
    }

    /**
     * Without topics of modules switched off and, outside the
     * administration, without those for it.
     *
     * @param \Closure(string): bool $enabled module id => switched on
     */
    public function visible(bool $admin, \Closure $enabled): self
    {
        return new self(array_values(array_filter(
            $this->topics,
            static fn(HelpTopic $t): bool => ($admin || !$t->admin) && ($t->module === '' || $enabled($t->module))
        )));
    }

    public function topic(string $id): ?HelpTopic
    {
        foreach ($this->topics as $topic) {
            if ($topic->id === $id) {
                return $topic;
            }
        }
        return null;
    }

    /**
     * The place that explains a page: the first key any section knows.
     *
     * @param list<string> $keys most exact first
     * @return array{string, string}|null topic id, section id
     */
    public function find(array $keys): ?array
    {
        foreach ($keys as $key) {
            foreach ($this->topics as $topic) {
                foreach ($topic->sections as $section) {
                    if (in_array($key, $section->keys, true)) {
                        return [$topic->id, $section->id];
                    }
                }
            }
        }
        return null;
    }

    /**
     * Sections with all words of the search, those with a hit in a heading first.
     *
     * @return list<array{topic: HelpTopic, section: HelpSection}>
     */
    public function search(string $term): array
    {
        $words = array_filter(preg_split('/\s+/u', mb_strtolower(trim($term))) ?: [], static fn(string $w): bool => $w !== '');
        if ($words === []) {
            return [];
        }
        $hits = [[], []];
        foreach ($this->topics as $topic) {
            foreach ($topic->sections as $section) {
                $head = mb_strtolower($topic->title . ' ' . $section->title);
                $all = $head . ' ' . mb_strtolower($section->plain());
                $has = static fn(string $where): bool => array_filter($words, static fn(string $w): bool => !str_contains($where, $w)) === [];
                if ($has($all)) {
                    $hits[$has($head) ? 0 : 1][] = ['topic' => $topic, 'section' => $section];
                }
            }
        }
        return [...$hits[0], ...$hits[1]];
    }
}
