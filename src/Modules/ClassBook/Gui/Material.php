<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

/**
 * Shows the material of an hour: always an ILIAS object or one page of a
 * learning module or wiki (sub), its current title and link are read from ILIAS.
 */
final class Material
{
    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    private static function alive(int $refId, int $sub): bool
    {
        return \ilObject::_exists($refId, true) && !\ilObject::_isInTrash($refId) && ($sub === 0 || self::pageTitle($refId, $sub) !== null);
    }

    /** Title of a page, null: this object has no such page (any more). */
    public static function pageTitle(int $refId, int $sub): ?string
    {
        $objId = \ilObject::_lookupObjId($refId);
        return match (\ilObject::_lookupType($objId)) {
            'lm' => \ilLMObject::_lookupType($sub, $objId) === 'pg' ? \ilLMObject::_lookupTitle($sub) : null,
            'wiki' => (int) \ilWikiPage::lookupWikiId($sub) === $objId ? \ilWikiPage::lookupTitle($sub) : null,
            default => null,
        };
    }

    /** "Title of the object" or "Title of the object: title of the page" */
    public static function currentTitle(int $refId, int $sub): string
    {
        $title = \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId));
        return $sub > 0 ? $title . ': ' . self::pageTitle($refId, $sub) : $title;
    }

    /** The current title, or the one it had when it was added. @param array{ref: int, sub: int, title: string} $m */
    public function title(array $m): string
    {
        $title = self::alive($m['ref'], $m['sub']) ? self::currentTitle($m['ref'], $m['sub']) : '';
        return $title !== '' ? $title : $m['title'];
    }

    /** Escaped link, only the title if the object or the page is gone. @param array{ref: int, sub: int, title: string} $m */
    public function link(array $m): string
    {
        $title = str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($this->title($m), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        if (!self::alive($m['ref'], $m['sub'])) {
            return '<span class="xsa-cb-gone">' . $title . ' (' . $this->plugin->txt('cb_material_gone') . ')</span>';
        }
        return '<a href="' . htmlspecialchars(self::url($m['ref'], $m['sub']), ENT_QUOTES) . '" target="_blank" rel="noopener">' . $title . '</a>';
    }

    /** The permanent links ILIAS itself uses for its pages. */
    private static function url(int $refId, int $sub): string
    {
        $type = \ilObject::_lookupType($refId, true);
        return match (true) {
            $sub === 0 => \ilLink::_getStaticLink($refId, $type),
            $type === 'lm' => \ilLink::_getStaticLink(null, 'pg', true, $sub . '_' . $refId),
            default => \ilLink::_getStaticLink(null, 'wiki', true, 'wpage_' . $sub . '_' . $refId),
        };
    }
}
