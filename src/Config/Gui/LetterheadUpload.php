<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\School\FreeLetter;

/**
 * Upload of a letterhead (Word file, or a copy of an ILIAS file): the same
 * form for the school's in the administration and a teacher's own one.
 * For ConfigTab subclasses.
 */
trait LetterheadUpload
{
    private function letterheadForm(string $titleKey, string $infoKey): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('saveUpload'));
        $form->setMultipart(true);
        $form->setTitle($this->txt($titleKey));
        $form->setDescription($this->txt($infoKey));
        $source = new \ilRadioGroupInputGUI($this->txt('ltr_docx_file'), 'source');
        $source->setRequired(true);
        $upload = new \ilRadioOption($this->txt('ltr_source_upload'), 'upload');
        $file = new \ilFileInputGUI($this->txt('ltr_docx_file'), 'file');
        $file->setSuffixes(['docx']);
        $file->setRequired(true);
        $upload->addSubItem($file);
        $source->addOption($upload);
        $ilias = new \ilRadioOption($this->txt('ltr_source_ilias'), 'ilias');
        $ilias->addSubItem(IliasFilePicker::input($this->plugin, $form, $this->txt('cfg_templates_ilias_file'), $this->txt('cfg_templates_ilias_file_info')));
        $source->addOption($ilias);
        $source->setValue('upload');
        $form->addItem($source);
        $form->addCommandButton($this->cmd('saveUpload'), $this->txt('ltr_upload_save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    /** Resource id of the posted file; null: the form shows what is wrong. */
    private function storeLetterhead(\ilPropertyFormGUI $form): ?string
    {
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return null;
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        $docx = static fn(string $name): bool => strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx';
        $ilias = (string) $form->getInput('source') === 'ilias';
        $rid = '';
        if ($ilias) {
            try {
                $rid = (new IliasTemplateSource($this->dic))->copyFile(IliasFilePicker::selectedRefId($form), $docx)['rid'];
            } catch (\Throwable) {
                // reported below
            }
        } else {
            $upload = $this->dic->upload();
            if (!$upload->hasBeenProcessed()) {
                $upload->process();
            }
            foreach ($upload->getResults() as $result) {
                if ($result->isOK() && $result->getSize() > 0 && $docx($result->getName())) {
                    $rid = $this->dic->resourceStorage()->manage()->upload($result, new ConfigStakeholder())->serialize();
                    break;
                }
            }
        }
        $fields = $rid !== '' ? TemplateFieldScanner::scan($files->getContent($rid)) : [];
        // without the address the file is no letterhead
        if (!FreeLetter::prints($fields, 'addressee_name') && !FreeLetter::prints($fields, 'address_word')) {
            $files->remove($rid);
            $form->getItemByPostVar($ilias ? IliasFilePicker::POSTVAR : 'file')->setAlert($this->txt($rid === '' ? 'ltr_file_invalid' : 'ltr_file_no_fields'));
            $form->setValuesByPost();
            return null;
        }
        $unknown = FreeLetter::unknown($fields);
        if ($unknown !== []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->e(sprintf($this->txt('ltr_head_unknown'), implode(', ', $unknown))), true);
        }
        return $rid;
    }
}
