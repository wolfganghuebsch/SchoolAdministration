<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

/**
 * What the AI is told and how its answer is read. The texts come from the
 * administration and the language file; here they are only put together.
 */
final class ChatPrompt
{
    /** The other plugin takes no longer instruction. */
    public const MAX_INSTRUCTION = 16000;
    public const MAX_QUESTION = 1000;
    private const MAX_HISTORY = 8;
    private const MAX_EARLIER = 2000;

    /**
     * @param string        $page     '' if unknown
     * @param list<Passage> $passages
     */
    public static function instruction(string $task, string $format, string $page, array $passages): string
    {
        $text = trim($task) . "\n\n" . trim($format) . ($page !== '' ? "\n\n" . $page : '');
        foreach ($passages as $i => $passage) {
            $text .= "\n\n[" . ($i + 1) . '] ' . $passage->label() . "\n" . $passage->text;
        }
        return mb_strcut($text, 0, self::MAX_INSTRUCTION);
    }

    /**
     * The chat is kept only in the browser and comes back with every
     * question, so it is checked: roles in turn, not too much of it.
     *
     * @return list<array{role: string, text: string}>
     */
    public static function history(mixed $sent): array
    {
        $history = [];
        foreach (is_array($sent) ? $sent : [] as $message) {
            $role = is_array($message) ? ($message['role'] ?? null) : null;
            $text = is_array($message) && is_string($message['text'] ?? null) ? trim(mb_scrub($message['text'])) : '';
            if (!in_array($role, ['user', 'assistant'], true) || $text === '') {
                continue;
            }
            $message = ['role' => $role, 'text' => mb_substr($text, 0, self::MAX_EARLIER)];
            $last = array_key_last($history);
            if ($last !== null && $history[$last]['role'] === $role) {
                $history[$last] = $message;
            } else {
                $history[] = $message;
            }
        }
        $history = array_slice($history, -self::MAX_HISTORY);
        // begins with a question, ends with an answer
        if (($history[0]['role'] ?? '') === 'assistant') {
            array_shift($history);
        }
        if (($history[array_key_last($history) ?? 0]['role'] ?? '') === 'user') {
            array_pop($history);
        }
        return $history;
    }

    /**
     * The last line names the passages used ("QUELLEN: 1, 3" or "QUELLEN: -").
     *
     * @param list<Passage> $passages
     * @return array{text: string, passages: list<Passage>, known: bool} known: false if the AI says that the help does not tell
     */
    public static function read(string $answer, array $passages): array
    {
        $answer = trim(mb_scrub($answer));
        if (preg_match('/\s*^[\W_]*(?:QUELLEN?|SOURCES?)[\s*_]*:(.*)\z/miu', $answer, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return ['text' => $answer, 'passages' => [], 'known' => true];
        }
        $used = [];
        preg_match_all('/\d+/', $m[1][0], $numbers);
        foreach ($numbers[0] as $number) {
            $passage = $passages[(int) $number - 1] ?? null;
            if ($passage !== null) {
                // several pieces of one page: one link
                $used[$passage->url] ??= $passage;
            }
        }
        return ['text' => trim(substr($answer, 0, $m[0][1])), 'passages' => array_values($used), 'known' => $used !== []];
    }

    /** The answer as HTML: paragraphs, lists, bold. Everything else stays text. */
    public static function html(string $text): string
    {
        $html = '';
        $open = '';
        $paragraph = [];
        $endParagraph = static function () use (&$html, &$paragraph): void {
            if ($paragraph !== []) {
                $html .= '<p>' . implode('<br>', $paragraph) . '</p>';
                $paragraph = [];
            }
        };
        $list = static function (string $tag, int $start = 1) use (&$html, &$open): void {
            if ($open !== $tag) {
                $html .= ($open !== '' ? '</' . $open . '>' : '') . ($tag !== '' ? '<' . $tag . ($start > 1 ? ' start="' . $start . '"' : '') . '>' : '');
                $open = $tag;
            }
        };
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                $endParagraph();
            } elseif (preg_match('/^(\d{1,2})[.)]\s+(.+)$/u', $line, $m) === 1) {
                $endParagraph();
                $list('ol', (int) $m[1]);
                $html .= '<li>' . self::inline($m[2]) . '</li>';
            } elseif (preg_match('/^[-*•]\s+(.+)$/u', $line, $m) === 1) {
                $endParagraph();
                $list('ul');
                $html .= '<li>' . self::inline($m[1]) . '</li>';
            } else {
                $list('');
                $paragraph[] = preg_match('/^#{1,6}\s+(.+)$/u', $line, $m) === 1 ? '<b>' . self::inline(str_replace('**', '', $m[1])) . '</b>' : self::inline($line);
            }
        }
        $endParagraph();
        $list('');
        return $html;
    }

    private static function inline(string $text): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
