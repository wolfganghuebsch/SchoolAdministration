<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\PublicLinks;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\TemplateCleaner;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\LettersGui;
use SchoolAdministration\School\Letterhead;

/**
 * Sub tab "General › Letter details": school-wide values for the letters
 * of all modules (name of the school, short ILIAS address) and the
 * letterhead of the class teachers for free letters (School\Letterhead).
 */
final class LetterDetailsTab extends ConfigTab
{
    use LetterheadUpload;

    public function getId(): string
    {
        return 'letterdetails';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'upload' => $this->letterheadForm('ltr_cfg_upload', 'ltr_cfg_info')->getHTML(),
            'saveUpload' => $this->saveUpload(),
            'template' => $this->template(),
            'confirmRemove' => $this->confirmRemove(),
            'remove' => $this->remove(),
            default => $this->render($this->buildForm()) . $this->letterheadPanel(),
        };
    }

    private function buildForm(): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $settings = new Settings();
        return $this->form([
            'name' => $field->text($this->txt('cfg_school_name'), $this->txt('cfg_school_name_info'))
                ->withMaxLength(255)
                ->withValue($settings->get(LettersGui::SCHOOL_SETTING)),
            'address' => $field->text($this->txt('cfg_letter_address'), $this->txt('cfg_letter_address_info'))
                ->withMaxLength(100)
                ->withValue($settings->get(PublicLinks::LETTER_ADDRESS_SETTING)),
        ]);
    }

    private function save(): string
    {
        $form = $this->buildForm();
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form) . $this->letterheadPanel();
        }
        $settings = new Settings();
        $settings->set(LettersGui::SCHOOL_SETTING, trim((string) ($data['name'] ?? '')));
        $settings->set(PublicLinks::LETTER_ADDRESS_SETTING, PublicLinks::shortAddress((string) ($data['address'] ?? '')));
        $this->success('cfg_school_saved');
        $this->redirect('show');
    }

    // ------------------------------------------------------------------
    // letterhead of the class teachers (user decision 2026-12-27)

    private function letterhead(): Letterhead
    {
        return new Letterhead($this->dic->database(), $this->dic->resourceStorage());
    }

    private function letterheadPanel(): string
    {
        $file = $this->letterhead()->school();
        $button = fn(string $key, string $action) => $this->ui->button()->standard($this->txt($key), $this->link($action));
        $buttons = $file === null
            ? [$button('ltr_cfg_upload', 'upload')]
            : [$button('ltr_download', 'template'), $button('ltr_own_replace', 'upload'), $button('ltr_cfg_remove', 'confirmRemove')];
        return $this->render($this->ui->panel()->standard($this->txt('ltr_cfg_title'), $this->ui->legacy(
            '<p>' . $this->e($this->txt('ltr_cfg_used')) . '</p>'
            . '<p><strong>' . $this->e($file === null ? $this->txt('ltr_cfg_none') : $file['name']) . '</strong></p>'
            . $this->render($buttons)
        )));
    }

    private function saveUpload(): string
    {
        $form = $this->letterheadForm('ltr_cfg_upload', 'ltr_cfg_info');
        $rid = $this->storeLetterhead($form);
        if ($rid === null) {
            return $form->getHTML();
        }
        $this->letterhead()->setSchool($rid, (int) $this->dic->user()->getId());
        $this->success('ltr_cfg_saved');
        $this->redirect('show');
    }

    /** Only a cleaned copy leaves the plugin. */
    private function template(): string
    {
        $file = $this->letterhead()->school();
        if ($file === null) {
            $this->redirect('show');
        }
        LetterFile::send($this->dic, TemplateCleaner::clean($file['bytes']), $file['name'], LetterFile::DOCX);
    }

    private function confirmRemove(): string
    {
        $file = $this->letterhead()->school();
        if ($file === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('remove'));
        $confirm->setHeaderText($this->txt('ltr_cfg_remove_confirm'));
        $confirm->addItem('school', '1', $this->e($file['name']));
        $confirm->setConfirm($this->txt('ltr_cfg_remove'), $this->cmd('remove'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function remove(): string
    {
        $this->letterhead()->removeSchool();
        $this->success('ltr_cfg_removed');
        $this->redirect('show');
    }
}
