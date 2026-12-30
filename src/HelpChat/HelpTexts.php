<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

use SchoolAdministration\Help\HelpBook;
use SchoolAdministration\Help\HelpSection;

/** The help and the example scenarios of the plugin as passages. */
final class HelpTexts
{
    /**
     * @param \Closure(string, string): string $url topic id, section id => address
     * @return list<Passage>
     */
    public static function passages(HelpBook $book, string $source, \Closure $url): array
    {
        $passages = [];
        foreach ($book->topics as $topic) {
            foreach ($topic->sections as $section) {
                $text = self::text($section);
                if ($text !== '') {
                    $passages[] = new Passage($source, $topic->title . ($section->title !== '' ? ' › ' . $section->title : ''), $text, $url($topic->id, $section->id));
                }
            }
        }
        return $passages;
    }

    /** With its steps numbered and the names of buttons in bold, as the answer shall have them. */
    private static function text(HelpSection $section): string
    {
        $lines = [];
        foreach ($section->blocks as $block) {
            foreach ($block['items'] ?? [] as $i => $item) {
                $lines[] = ($block['type'] === 'steps' ? $i + 1 . '. ' : '- ') . $item;
            }
            if (!isset($block['items']) && $block['type'] !== 'image') {
                $lines[] = $block['text'] ?? '';
            }
        }
        return implode("\n", $lines);
    }
}
