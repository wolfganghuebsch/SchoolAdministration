<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Config;

use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\IliasFilePicker;
use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\ClassBook\Backup\OwnFormat;
use SchoolAdministration\Modules\ClassBook\Backup\SheetFiller;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;

/** Modules › Klassenbuch › Excel-Format: an Excel file of the school with placeholders, beside the standard. */
final class FormatTab extends ConfigTab
{
    public function getId(): string
    {
        return 'cbformat';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function readActions(): array
    {
        return [...parent::readActions(), 'sample', 'download', 'confirmRemove'];
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'save' => $this->save(),
            'sample' => $this->sample(),
            'download' => $this->download(),
            'confirmRemove' => $this->confirmRemove(),
            'remove' => $this->remove(),
            default => $this->page($this->uploadForm()),
        };
    }

    private function format(): OwnFormat
    {
        return new OwnFormat($this->dic->database(), $this->dic->resourceStorage());
    }

    private function page(\ilPropertyFormGUI $form): string
    {
        $button = $this->ui->button();
        $format = $this->format()->get();
        $html = Intro::html($this->plugin, 'cb_cfg_format_info');
        if ($format !== null) {
            $html .= $this->render($this->ui->panel()->standard(Html::e($format['title']), $this->ui->legacy('<p>' . $this->e($format['name']) . '</p>' . $this->render([
                $button->standard($this->lng('download'), $this->link('download')),
                $button->standard($this->txt('cb_format_remove'), $this->link('confirmRemove')),
            ]))));
        }
        $list = '';
        foreach (['single' => OwnFormat::SINGLE, 'student' => OwnFormat::STUDENT, 'hour' => OwnFormat::HOUR, 'across' => OwnFormat::ACROSS] as $key => $names) {
            $list .= '<p><strong>' . $this->e($this->txt('cb_format_' . $key)) . '</strong><br>' . $this->e(implode(' ', array_map(static fn(string $n): string => '[' . $n . ']', $names))) . '</p>';
        }
        return $html . $form->getHTML() . $this->render($this->ui->panel()->standard($this->txt('cb_format_placeholders'), $this->ui->legacy(
            '<p>' . $this->render($button->standard($this->txt('cb_format_sample'), $this->link('sample'))) . '</p>' . $list
        )));
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('save'));
        $form->setMultipart(true);
        $form->setShowTopButtons(false);
        $old = $this->format()->get();
        $form->setTitle($this->txt($old === null ? 'cb_format_add' : 'cb_format_replace'));
        $title = new \ilTextInputGUI($this->txt('cb_format_title'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(100);
        $title->setInfo($this->txt('cb_format_title_info'));
        $title->setValue($old['title'] ?? '');
        $form->addItem($title);
        $source = new \ilRadioGroupInputGUI($this->txt('cb_format_file'), 'source');
        $source->setRequired(true);
        $upload = new \ilRadioOption($this->txt('ltr_source_upload'), 'upload');
        $file = new \ilFileInputGUI($this->txt('cb_format_file'), 'file');
        $file->setSuffixes(['xlsx']);
        $file->setRequired(true);
        $upload->addSubItem($file);
        $source->addOption($upload);
        $ilias = new \ilRadioOption($this->txt('ltr_source_ilias'), 'ilias');
        $ilias->addSubItem(IliasFilePicker::input($this->plugin, $form, $this->txt('cfg_templates_ilias_file'), $this->txt('cb_format_ilias_info')));
        $source->addOption($ilias);
        $source->setValue('upload');
        $form->addItem($source);
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        return $form;
    }

    private function save(): string
    {
        $form = $this->uploadForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->page($form);
        }
        $files = new ResourceFiles($this->dic->resourceStorage());
        $xlsx = static fn(string $name): bool => strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xlsx';
        $ilias = (string) $form->getInput('source') === 'ilias';
        $rid = '';
        if ($ilias) {
            try {
                $rid = (new IliasTemplateSource($this->dic))->copyFile(IliasFilePicker::selectedRefId($form), $xlsx)['rid'];
            } catch (\Throwable) {
                // reported below
            }
        } else {
            $upload = $this->dic->upload();
            if (!$upload->hasBeenProcessed()) {
                $upload->process();
            }
            foreach ($upload->getResults() as $result) {
                if ($result->isOK() && $result->getSize() > 0 && $xlsx($result->getName())) {
                    $rid = $this->dic->resourceStorage()->manage()->upload($result, new ConfigStakeholder())->serialize();
                    break;
                }
            }
        }
        try {
            $found = $rid !== '' ? SheetFiller::placeholders($files->getContent($rid)) : [];
        } catch (\Throwable) {
            $found = [];
        }
        $unknown = array_filter($found, static fn(string $n): bool => !in_array(SheetFiller::key($n), OwnFormat::known(), true));
        if (count($unknown) === count($found)) {
            $files->remove($rid);
            $form->getItemByPostVar($ilias ? IliasFilePicker::POSTVAR : 'file')->setAlert($this->txt('cb_format_none'));
            $form->setValuesByPost();
            return $this->page($form);
        }
        $this->format()->set(trim((string) $form->getInput('title')), $rid, (int) $this->dic->user()->getId());
        $this->success('cfg_saved');
        if ($unknown !== []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->e(sprintf($this->txt('cb_format_unknown'), implode(', ', $unknown))), true);
        }
        $this->redirect('show');
    }

    private function sample(): never
    {
        \ilUtil::deliverData(OwnFormat::sample(), $this->txt('cb_format_sample_name') . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        exit;
    }

    private function download(): never
    {
        $format = $this->format()->get();
        if ($format !== null) {
            (new ResourceFiles($this->dic->resourceStorage()))->deliver($format['rid']);
        }
        $this->redirect('show');
    }

    private function confirmRemove(): string
    {
        $format = $this->format()->get();
        if ($format === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('remove'));
        $confirm->setHeaderText($this->txt('cb_format_remove_confirm'));
        $confirm->addItem('format', '1', Html::e($format['title']));
        $confirm->setConfirm($this->txt('cb_format_remove'), $this->cmd('remove'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function remove(): never
    {
        if ($this->dic->http()->request()->getMethod() === 'POST') {
            $this->format()->remove();
            $this->success('cb_format_removed');
        }
        $this->redirect('show');
    }
}
