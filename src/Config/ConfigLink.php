<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Link from a page of an object to a page of the plugin administration, so
 * that a hint leads there with one click. Only for who may change it.
 */
final class ConfigLink
{
    /** @param string $command e.g. "prtracks_show"; only "show" pages need no token */
    public static function to(string $command): ?string
    {
        global $DIC;
        $settings = array_values(\ilObject::_getObjectsByType('cmps'))[0] ?? null;
        $refId = $settings !== null ? (int) (array_values(\ilObject::_getAllReferences((int) $settings['obj_id']))[0] ?? 0) : 0;
        if ($refId <= 0 || !$DIC->rbac()->system()->checkAccess('write', $refId)) {
            return null;
        }
        $ctrl = $DIC->ctrl();
        $class = \ilSchoolAdministrationConfigGUI::class;
        $parameters = [
            'ref_id' => $refId,
            'ctype' => 'components/ILIAS',
            'cname' => 'Repository',
            'slot_id' => 'robj',
            'plugin_id' => 'xsa',
            'pname' => 'SchoolAdministration',
        ];
        foreach ($parameters as $name => $value) {
            $ctrl->setParameterByClass($class, $name, $value);
        }
        $link = $ctrl->getLinkTargetByClass([\ilAdministrationGUI::class, \ilObjComponentSettingsGUI::class, $class], $command);
        foreach (array_keys($parameters) as $name) {
            $ctrl->setParameterByClass($class, $name, null);
        }
        return $link;
    }
}
