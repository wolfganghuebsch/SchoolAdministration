<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\UI\Html;

/**
 * The Bildungsgang is chosen ONCE per class, before the modules (user
 * decision 2026-12-27, "die frage ist doch auch, wann man die schulform
 * wählt"): as long as it is missing, the first page of the class and "Modul
 * hinzufügen" show one small box with the choice, saved right there; there
 * is no setup step. Every module follows the class's choice. With only one
 * Bildungsgang the plugin sets it itself (Hub\GroupSetup).
 */
final class TrackChoice
{
    public const CMD = 'saveTrack';
    private const BACK = 'xsa_track_back';
    private const BACK_COMMANDS = ['showOverview', 'addEntry', 'showContent'];

    /** The class has no Bildungsgang yet, but the administration has made some. */
    public static function missing(int $objId): bool
    {
        global $DIC;
        return \ilObjSchoolAdministration::lookupSchoolFormId($objId) === 0
            && (new SchoolFormRepository($DIC->database()))->all() !== [];
    }

    /** The box: the choice for class teachers and the school management, else whom to ask. */
    public static function box(\ilObjSchoolAdministrationGUI $gui, \ilPlugin $plugin, int $objId, int $refId, string $back): string
    {
        global $DIC;
        $renderer = $DIC->ui()->renderer();
        $factory = $DIC->ui()->factory();
        if (!\ilSchoolAdministrationManageGUI::mayUse($refId)) {
            return $renderer->render($factory->messageBox()->info($plugin->txt('track_missing') . ' ' . $plugin->txt('pr_no_track_ask')));
        }
        $tracks = [];
        foreach ((new SchoolFormRepository($DIC->database()))->all() as $id => $title) {
            $tracks[(string) $id] = $title;
        }
        $form = new \ilPropertyFormGUI();
        $form->setTitle($plugin->txt('track_question'));
        $form->setDescription($plugin->txt('track_question_info'));
        $form->setFormAction($DIC->ctrl()->getFormAction($gui, self::CMD));
        $form->setShowTopButtons(false);
        $select = new \ilSelectInputGUI($plugin->txt('hub_track'), 'track');
        $select->setOptions(['' => $DIC->language()->txt('please_select')] + Html::options($tracks));
        $proposal = self::fromAbsent($objId);
        if (isset($tracks[(string) $proposal])) {
            $select->setValue((string) $proposal);
        }
        $select->setRequired(true);
        $form->addItem($select);
        $hidden = new \ilHiddenInputGUI(self::BACK);
        $hidden->setValue(in_array($back, self::BACK_COMMANDS, true) ? $back : 'showOverview');
        $form->addItem($hidden);
        $form->addCommandButton(self::CMD, $DIC->language()->txt('save'));
        $DIC->ui()->mainTemplate()->addCss($plugin->getDirectory() . '/templates/css/touch.css');
        return $form->getHTML();
    }

    /** An Absentismus class of the object chose one before (its own field until 1.7.171): proposed, never set by itself. */
    private static function fromAbsent(int $objId): int
    {
        global $DIC;
        $db = $DIC->database();
        if (!$db->tableExists('xsa_abs_class')) {
            return 0;
        }
        $set = $db->queryF(
            'SELECT c.form_id FROM xsa_abs_class c JOIN xsa_entry e ON e.id = c.entry_id WHERE e.obj_id = %s AND c.form_id > 0 ORDER BY c.entry_id DESC',
            ['integer'],
            [$objId]
        );
        $row = $db->fetchAssoc($set);
        return $row ? (int) $row['form_id'] : 0;
    }

    /** Saves the choice (only while none is set: a choice made in the meantime stays), then back to the page. */
    public static function save(\ilObjSchoolAdministrationGUI $gui, \ilPlugin $plugin, int $refId): never
    {
        global $DIC;
        $post = $DIC->http()->wrapper()->post();
        $string = $DIC->refinery()->kindlyTo()->string();
        $id = $post->has('track') ? $post->retrieve('track', $string) : '';
        $back = $post->has(self::BACK) ? $post->retrieve(self::BACK, $string) : '';
        $tpl = $DIC->ui()->mainTemplate();
        $objId = (int) \ilObject::_lookupObjId($refId);
        if (\ilSchoolAdministrationManageGUI::mayUse($refId) && \ilObjSchoolAdministration::lookupSchoolFormId($objId) === 0) {
            if (isset((new SchoolFormRepository($DIC->database()))->all()[(int) $id])) {
                $object = new \ilObjSchoolAdministration($refId);
                $object->setSchoolFormId((int) $id);
                $object->update();
                $tpl->setOnScreenMessage('success', $plugin->txt('track_saved'), true);
            } else {
                $tpl->setOnScreenMessage('failure', $plugin->txt('pr_track_choose'), true);
            }
        }
        $DIC->ctrl()->redirect($gui, in_array($back, self::BACK_COMMANDS, true) ? $back : 'showOverview');
    }
}
