<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Pages "Rechte" (permissions) of ILIAS itself: the plugin only leads there,
 * the administration changes them.
 */
final class PermissionLink
{
    public static function ofCategory(int $refId): string
    {
        return self::to([\ilRepositoryGUI::class, \ilObjCategoryGUI::class], $refId);
    }

    /** Who may use the mails of ILIAS. */
    public static function ofMail(): string
    {
        return self::to([\ilAdministrationGUI::class, \ilObjMailGUI::class], \ilMailGlobalServices::getMailObjectRefId());
    }

    /** @param list<class-string> $path the page of the object comes last */
    private static function to(array $path, int $refId): string
    {
        global $DIC;
        $class = $path[count($path) - 1];
        $DIC->ctrl()->setParameterByClass($class, 'ref_id', $refId);
        $link = $DIC->ctrl()->getLinkTargetByClass([...$path, \ilPermissionGUI::class], 'perm');
        $DIC->ctrl()->clearParameterByClass($class, 'ref_id');
        return $link;
    }
}
