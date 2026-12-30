<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Hub\LearningPages;

/**
 * Link from a page of an object to a page of the plugin administration, so
 * that a hint leads there with one click. Only for who may change it.
 */
final class ConfigLink
{
    /** The plugin administration in the tree of ILIAS: its rights say who may open it. */
    public static function refId(): int
    {
        $settings = array_values(\ilObject::_getObjectsByType('cmps'))[0] ?? null;
        return $settings !== null ? (int) (array_values(\ilObject::_getAllReferences((int) $settings['obj_id']))[0] ?? 0) : 0;
    }

    /** A page of the administration of LearningPageAssistant; null without that plugin or without the right. */
    public static function toLearningPages(string $section): ?string
    {
        global $DIC;
        $class = 'ilLearningPageAssistantConfigGUI';
        try {
            foreach ($DIC['component.repository']->getPlugins() as $info) {
                if ($info->getName() === LearningPages::PLUGIN && $info->isActive()) {
                    $slot = $info->getPluginSlot();
                    return self::build($class, [
                        'ctype' => $slot->getComponent()->getType(),
                        'cname' => $slot->getComponent()->getName(),
                        'slot_id' => $slot->getId(),
                        'plugin_id' => $info->getId(),
                        'pname' => $info->getName(),
                        'xlpa_section' => $section,
                    ], 'configure');
                }
            }
        } catch (\ilCtrlException) {
            // another version without this page: the hint names the place
        }
        return null;
    }

    /** @param string $command e.g. "prtracks_show"; only "show" pages need no token */
    public static function to(string $command): ?string
    {
        return self::build(\ilSchoolAdministrationConfigGUI::class, [
            'ctype' => 'components/ILIAS',
            'cname' => 'Repository',
            'slot_id' => 'robj',
            'plugin_id' => 'xsa',
            'pname' => 'SchoolAdministration',
        ], $command);
    }

    /** @param array<string, string> $parameters */
    private static function build(string $class, array $parameters, string $command): ?string
    {
        global $DIC;
        $refId = self::refId();
        if ($refId <= 0 || !$DIC->rbac()->system()->checkAccess('write', $refId)) {
            return null;
        }
        $ctrl = $DIC->ctrl();
        $parameters = ['ref_id' => (string) $refId] + $parameters;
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
