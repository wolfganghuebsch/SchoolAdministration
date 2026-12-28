<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;

/**
 * Settings › Klasse: the title of the module entry, kept apart from the
 * class (the group of the object, read-only here), the Bildungsgang of the
 * class (read-only) and the class teacher for the letters.
 */
final class ClassGui extends AbsentPage
{
    public const COMMANDS = ['absClass', 'absClassSave'];

    public function execute(string $command): string
    {
        return $command === 'absClassSave' ? $this->save() : $this->show();
    }

    private function show(): string
    {
        return $this->page($this->render($this->form()));
    }

    private function page(string $form): string
    {
        $html = $this->intro('abs_class_info');
        if ((new SchoolFormRepository($this->dic->database()))->all() === []) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('abs_class_no_forms')));
        }
        return $html . $form;
    }

    private function form(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $class = $this->schoolClass();
        $user = $this->dic->user();
        $field = $this->ui->input()->field();
        $forms = [];
        foreach ((new SchoolFormRepository($this->dic->database()))->all() as $id => $title) {
            $forms[(string) $id] = $title;
        }
        $objId = (int) \ilObject::_lookupObjId($this->gui->getRefId());
        $entryInputs = [
            'name' => $field->text($this->txt('abs_class_name'), $this->txt('abs_class_name_info'))
                ->withRequired(true)
                ->withMaxLength(100)
                ->withValue($this->gui->getEntry()->title),
        ];
        // the class is the group of the object, never the title of this entry (user message 2026-12-27)
        $inputs = [
            'class_view' => $field->text($this->txt('abs_class_class'), $this->txt('abs_class_class_info'))
                ->withValue(\ilObjSchoolAdministration::lookupClassTitle($objId))
                ->withDisabled(true),
        ];
        $objectTrack = \ilObjSchoolAdministration::lookupSchoolFormId($objId);
        if ($objectTrack > 0) {
            $inputs['form_view'] = $field->text($this->txt('abs_form_title'), $this->txt('abs_class_form_of_object'))
                ->withValue($forms[(string) $objectTrack] ?? '')
                ->withDisabled(true);
        }
        // no own choice here: the class's Bildungsgang applies (user decision 2026-12-27, School\Gui\TrackChoice)
        $inputs['teacher'] = $field->text($this->txt('abs_class_teacher'), $this->txt('abs_class_teacher_info'))
            ->withMaxLength(255)
            ->withValue($class->teacherName !== '' ? $class->teacherName : trim($user->getFirstname() . ' ' . $user->getLastname()));
        $inputs['initials'] = $field->text($this->txt('abs_class_initials'), $this->txt('abs_class_initials_info'))
            ->withMaxLength(20)
            ->withValue($class->teacherInitials);
        return $this->ui->input()->container()->form()->standard(
            $this->ctrl->getFormAction($this->gui, 'absClassSave'),
            [
                'entry' => $field->section($entryInputs, $this->txt('abs_class_entry')),
                'class' => $field->section($inputs, $this->txt('abs_tab_class')),
            ]
        );
    }

    private function save(): string
    {
        $form = $this->form()->withRequest($this->dic->http()->request());
        $data = $form->getData();
        if (!is_array($data)) {
            return $this->page($this->render($form));
        }
        $values = $data['class'];
        $title = trim((string) ($data['entry']['name'] ?? ''));
        $class = $this->schoolClass();
        $class->formId = (int) ($values['form'] ?? $class->formId);
        $class->teacherName = trim((string) ($values['teacher'] ?? ''));
        $class->teacherInitials = trim((string) ($values['initials'] ?? ''));
        $class->lastActivity = time();
        $this->classes->save($class);
        $entry = $this->gui->getEntry();
        $entry->title = $title;
        (new EntryRepository($this->dic->database()))->update($entry);
        // setting up a new class: on to the student list; else stay here
        if ($this->students->count($this->entryId) === 0 && $this->students->count($this->entryId, true) === 0) {
            $this->redirect('absData');
        }
        $this->message('success', $this->dic->language()->txt('msg_obj_modified'), true);
        $this->redirect('absClass');
    }
}
