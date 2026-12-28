<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

use ILIAS\DI\Container;
use ILIAS\Filesystem\Stream\Streams;

/**
 * File names of letters, the same in every module (user question 2026-12-27,
 * "kann man die dateinamen anpassen"): what it is, the class, for whom, the
 * date of the letter, e.g. "Blauer Brief BFS1 minderjährig 10.01.2027.docx".
 * Umlauts stay; core's deliverData() would replace them.
 */
final class LetterFile
{
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** The parts that are not empty; a part that the name already has is not repeated. Without extension. */
    public static function name(string ...$parts): string
    {
        $name = '';
        foreach ($parts as $part) {
            $part = trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ._-]+/u', ' ', $part));
            $part = trim((string) preg_replace('/ {2,}/', ' ', $part), ' .');
            $part = mb_substr($part, 0, 60);
            // "1" may be a number of something else
            if ($part !== '' && (mb_strlen($part) < 3 || !preg_match('/(?<![\p{L}\p{N}])' . preg_quote($part, '/') . '(?![\p{L}\p{N}])/iu', $name))) {
                $name .= ' ' . $part;
            }
        }
        return ltrim($name, ' .');
    }

    /** One class for all: its name, else the name of the group. @param list<string> $classes from the student list */
    public static function className(array $classes, string $group): string
    {
        $classes = array_values(array_unique(array_filter(array_map('trim', $classes))));
        return count($classes) === 1 ? $classes[0] : trim($group);
    }

    public static function disposition(string $fileName, bool $inline = false): string
    {
        $ascii = strtr($fileName, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        return ($inline ? 'inline' : 'attachment')
            . '; filename="' . preg_replace('/[^\x20-\x7e]|["%\\\\]/', '_', (string) preg_replace('/[^\x00-\x7f]/u', '_', $ascii)) . '"'
            . "; filename*=UTF-8''" . rawurlencode($fileName);
    }

    public static function send(Container $dic, string $bytes, string $fileName, string $mime, bool $inline = false): never
    {
        $http = $dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', self::disposition($fileName, $inline))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Streams::ofString($bytes)));
        $http->sendResponse();
        $http->close();
        exit;
    }
}
