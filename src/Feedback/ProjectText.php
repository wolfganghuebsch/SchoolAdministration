<?php

declare(strict_types=1);

namespace SchoolAdministration\Feedback;

/**
 * The chosen messages as plain text for the developers: without sender and
 * date. The administration checks and changes the text before copying it;
 * nothing is sent.
 */
final class ProjectText
{
    /**
     * @param list<Feedback>        $list
     * @param array<string, string> $kinds   kind => label
     * @param string                $version "Version %s"
     * @param string                $pluginName
     */
    public static function build(array $list, array $kinds, string $version, string $pluginName): string
    {
        $blocks = [];
        foreach ($list as $i => $f) {
            $where = implode(', ', array_filter([$f->place($pluginName), $f->version !== '' ? sprintf($version, $f->version) : '']));
            $blocks[] = ($i + 1) . '. ' . ($kinds[$f->kind] ?? $f->kind) . ($where !== '' ? ' (' . $where . ')' : '') . "\n" . trim($f->message);
        }
        return implode("\n\n", $blocks);
    }
}
