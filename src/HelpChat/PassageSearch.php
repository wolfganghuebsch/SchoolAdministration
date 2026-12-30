<?php

declare(strict_types=1);

namespace SchoolAdministration\HelpChat;

/**
 * Finds the passages of the help that fit a question, by its words (BM25:
 * rare words count more, long texts a little less). No AI, no index: the
 * help is small. Words are cut to their stem, so that "entschuldige" finds
 * "Entschuldigen".
 */
final class PassageSearch
{
    /** Words that say nothing about the subject (German and English). */
    private const STOP = [
        'aber', 'alle', 'allen', 'alles', 'also', 'auch', 'auf', 'aus', 'bei', 'beim', 'bin', 'bitte', 'brauche', 'dabei', 'dafür', 'damit', 'dann', 'das', 'dass', 'dazu', 'dem',
        'den', 'denn', 'der', 'des', 'die', 'dies', 'diese', 'diesem', 'diesen', 'dieser', 'dieses', 'doch', 'dort', 'durch', 'ein', 'eine', 'einem', 'einen', 'einer', 'eines',
        'einmal', 'etwas', 'für', 'geht', 'gibt', 'habe', 'haben', 'hallo', 'hat', 'hier', 'ich', 'ihr', 'ihre', 'ihren', 'immer', 'ins', 'ist', 'jede', 'jeden', 'jeder', 'jemand', 'jemanden',
        'kann', 'kein', 'keine', 'keinen', 'können', 'könnte', 'machen', 'mache', 'macht', 'man', 'mehr', 'mein', 'meine', 'meinem', 'meinen', 'meiner', 'mich', 'mir', 'mit', 'möchte', 'muss', 'nach', 'neu', 'neue', 'neuen', 'neuer', 'neues',
        'nicht', 'noch', 'nun', 'nur', 'oder', 'ohne', 'schon', 'sehr', 'sein', 'seine', 'sich', 'sie', 'sind', 'soll', 'sollen', 'über', 'und', 'uns', 'unter', 'vom', 'von', 'vor',
        'wann', 'warum', 'was', 'welche', 'welcher', 'welches', 'wenn', 'wer', 'werden', 'wie', 'wieso', 'will', 'wir', 'wird', 'wohin', 'wollen', 'zum', 'zur', 'zwei',
        'danke', 'funktioniert', 'hilfe', 'frage', 'ilias', 'schulias',
        'about', 'and', 'any', 'are', 'can', 'could', 'does', 'for', 'from', 'get', 'has', 'have', 'hello', 'help', 'how', 'into', 'its', 'like', 'make', 'must', 'need', 'new', 'not', 'one', 'please',
        'should', 'some', 'that', 'the', 'their', 'them', 'then', 'there', 'these', 'they', 'this', 'want', 'was', 'what', 'when', 'where', 'which', 'who', 'why', 'with', 'would', 'you', 'your',
    ];
    private const ENDINGS = ['ungen', 'ung', 'sten', 'est', 'ing', 'en', 'er', 'es', 'em', 'et', 'ed', 'st', 'e', 'n', 's', 't'];
    private const K = 1.2;
    private const B = 0.5;
    /** A word in a heading counts like so many in the text. */
    private const TITLE = 3;
    private const EARLIER = 0.4;
    private const PAGE = 0.2;
    /** Passages much weaker than the best one only cost money. */
    private const FLOOR = 0.3;

    /** @return list<string> stems of the words that say something */
    public static function stems(string $text): array
    {
        $stems = [];
        foreach (self::words($text) as $word) {
            if (mb_strlen($word) >= 3 && !in_array($word, self::STOP, true)) {
                $stems[self::stem($word)] = true;
            }
        }
        // PHP makes numbers of keys like "2027"
        return array_map(strval(...), array_keys($stems));
    }

    /**
     * @param list<Passage> $passages
     * @param string        $earlier questions before this one, for "und wie nehme ich das zurück?"
     * @param string        $page    names of the page the person comes from; it only decides between hits
     * @param int           $others  passages known not to have any of the words (left out before)
     * @param int           $bytes   room for all texts together
     * @return list<Passage> best first; empty if no word of the questions stands anywhere
     */
    public static function find(array $passages, string $question, string $earlier, string $page, int $bytes, int $max = 12, int $others = 0): array
    {
        $weights = [];
        foreach ([[$page, self::PAGE], [$earlier, self::EARLIER], [$question, 1.0]] as [$text, $weight]) {
            foreach (self::stems($text) as $stem) {
                $weights[$stem] = $weight;
            }
        }
        if ($weights === [] || $passages === []) {
            return [];
        }
        $counts = [];
        $lengths = [];
        foreach ($passages as $i => $passage) {
            $words = [...array_merge(...array_fill(0, self::TITLE, self::words($passage->title))), ...self::words($passage->text)];
            $lengths[$i] = max(1, count($words));
            $words = array_count_values($words);
            foreach (array_keys($weights) as $stem) {
                $counts[$stem][$i] = self::count($words, (string) $stem);
            }
        }
        $average = array_sum($lengths) / count($lengths);
        $total = count($passages) + $others;
        $scores = [];
        foreach ($weights as $stem => $weight) {
            $in = count(array_filter($counts[$stem]));
            $rare = log(1 + ($total - $in + 0.5) / ($in + 0.5));
            foreach ($counts[$stem] as $i => $count) {
                if ($count > 0) {
                    $scores[$i][$weight <= self::PAGE ? 'page' : 'asked'][] = $weight * $rare * $count * (self::K + 1) / ($count + self::K * (1 - self::B + self::B * $lengths[$i] / $average));
                }
            }
        }
        $sums = [];
        foreach ($scores as $i => $score) {
            if (isset($score['asked'])) {
                $sums[$i] = array_sum($score['asked']) + array_sum($score['page'] ?? []);
            }
        }
        arsort($sums);
        $found = [];
        foreach ($sums as $i => $sum) {
            $size = strlen($passages[$i]->label() . $passages[$i]->text);
            if (count($found) >= $max || $sum < self::FLOOR * reset($sums)) {
                break;
            }
            if ($size <= $bytes) {
                $found[] = $passages[$i];
                $bytes -= $size;
            }
        }
        return $found;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        // "Schüler*innen" and "To-do" are one word
        $text = (string) preg_replace(['/\*innen\b/u', '/\bto[- ]?dos?\b/u'], ['', 'todo'], mb_strtolower($text));
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function stem(string $word): string
    {
        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($word, $ending) && mb_strlen($word) - strlen($ending) >= 4) {
                return mb_substr($word, 0, -strlen($ending));
            }
        }
        return $word;
    }

    /** @param array<string|int, int> $words word => how often */
    private static function count(array $words, string $stem): float
    {
        $count = 0.0;
        $length = mb_strlen($stem);
        foreach ($words as $word => $times) {
            $word = (string) $word;
            $count += $times * match (true) {
                $word === $stem => 1.0,
                // short words only as a whole: "uhr" is not in "uhrzeit"
                $length < 4 => 0.0,
                str_starts_with($word, $stem) => 1.0,
                // German compounds: "liste" finds "Klassenliste" and the other way round,
                // but "entschuldigen" has nothing to do with "Schule"; "lese … ein" finds "einlesen"
                str_ends_with(self::stem($word), $stem), str_ends_with(rtrim($word, 'n'), $stem), $length >= 6 && str_contains($word, $stem) => 0.6,
                mb_strlen(self::stem($word)) >= 4 && (str_starts_with($stem, self::stem($word)) || str_ends_with($stem, self::stem($word))) => 0.4,
                default => 0.0,
            };
        }
        return $count;
    }
}
