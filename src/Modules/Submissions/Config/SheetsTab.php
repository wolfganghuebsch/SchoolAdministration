<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Submissions\Config;

use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\IliasFilePicker;
use SchoolAdministration\Config\IliasTemplateSource;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Modules\Submissions\Data\SheetRepository;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Abgaben › Zettel: sheets the teachers can attach to a
 * submission (e.g. the form for the parents' evening). A submission gets a
 * copy, so changing or deleting a sheet here never changes a submission.
 */
final class SheetsTab extends ConfigTab
{
    private const NS = 'xsa_sbmsheet';
    private const PARAM = 'sbm_sheet';

    public function getId(): string
    {
        return 'sbmsheets';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'add' => $this->sheetForm(null)->getHTML(),
            'edit' => $this->sheetForm($this->requested())->getHTML(),
            'save' => $this->save(),
            'download' => $this->download(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function sheets(): SheetRepository
    {
        return new SheetRepository($this->dic->database());
    }

    private function files(): ResourceFiles
    {
        return new ResourceFiles($this->dic->resourceStorage());
    }

    /** @return array{id: int, title: string, file_rid: string} */
    private function requested(): array
    {
        $id = ListTable::getRequestedId(self::NS);
        $id = $id > 0 ? $id : $this->queryInt(self::PARAM);
        $sheet = $this->sheets()->get($id);
        if ($sheet === null) {
            $this->redirect('show');
        }
        return $sheet;
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'sbm_cfg_sheets_info');
        $add = $this->ui->button()->primary($this->txt('sbm_sheet_add'), $this->link('add'));
        $sheets = $this->sheets()->all();
        if ($sheets === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('sbm_sheets_none'))->withButtons([$add]));
        }
        $this->dic->toolbar()->addComponent($add);
        $records = [];
        foreach ($sheets as $sheet) {
            $records[] = [
                'id' => (string) $sheet['id'],
                'data' => [
                    'title' => ListTable::text($sheet['title']),
                    'file' => ListTable::text($this->files()->getFileName($sheet['file_rid']) ?: '–'),
                ],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_sbm_sheets', $this->txt('cfg_tab_sbmsheets'), [
            'title' => $column->text($this->lng('title')),
            'file' => $column->text($this->txt('sbm_sheet_file')),
        ], $records, 100))
            ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
            ->withRowAction('download', $this->lng('download'), $this->link('download'), self::NS)
            ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS)
            ->render();
    }

    private function sheetForm(?array $sheet): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        if ($sheet !== null) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $sheet['id']);
        }
        $form->setFormAction($this->formAction('save'));
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        $form->setMultipart(true);
        $form->setTitle($this->txt($sheet === null ? 'sbm_sheet_add' : 'sbm_sheet_edit'));
        $title = new \ilTextInputGUI($this->lng('title'), 'title');
        $title->setRequired(true);
        $title->setMaxLength(200);
        $title->setInfo($this->txt('sbm_sheet_title_info'));
        $title->setValue($sheet['title'] ?? '');
        $form->addItem($title);
        // the file: kept, uploaded or taken from an ILIAS file (a copy)
        $source = new \ilRadioGroupInputGUI($this->txt('sbm_sheet_file'), 'source');
        $source->setRequired(true);
        if ($sheet !== null && $sheet['file_rid'] !== '') {
            $source->addOption(new \ilRadioOption(sprintf($this->txt('sbm_sheet_keep'), Html::e($this->files()->getFileName($sheet['file_rid']))), 'keep'));
        }
        $upload = new \ilRadioOption($this->txt('sbm_sheet_upload'), 'upload');
        $file = new \ilFileInputGUI($this->txt('sbm_sheet_file'), 'file');
        $file->setSuffixes(SheetRepository::EXTENSIONS);
        $file->setRequired(true);
        $file->setInfo($this->txt('sbm_sheet_file_info'));
        $upload->addSubItem($file);
        $source->addOption($upload);
        $ilias = new \ilRadioOption($this->txt('sbm_sheet_ilias'), 'ilias');
        $ilias->addSubItem(IliasFilePicker::input($this->plugin, $form, $this->txt('sbm_sheet_ilias_file'), $this->txt('sbm_sheet_ilias_info')));
        $source->addOption($ilias);
        $source->setValue($sheet !== null && $sheet['file_rid'] !== '' ? 'keep' : 'upload');
        $form->addItem($source);
        $form->addCommandButton($this->cmd('save'), $this->lng('save'));
        $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        return $form;
    }

    private function save(): string
    {
        $id = $this->queryInt(self::PARAM);
        $sheet = $id > 0 ? $this->sheets()->get($id) : null;
        $form = $this->sheetForm($sheet);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $rid = $sheet['file_rid'] ?? '';
        $new = '';
        $choice = (string) $form->getInput('source');
        if ($choice === 'upload') {
            $upload = $this->dic->upload();
            if (!$upload->hasBeenProcessed()) {
                $upload->process();
            }
            foreach ($upload->getResults() as $result) {
                if ($result->isOK() && $result->getSize() > 0 && SheetRepository::allowed($result->getName())) {
                    $new = $this->dic->resourceStorage()->manage()->upload($result, new ConfigStakeholder())->serialize();
                    break;
                }
            }
            if ($new === '') {
                $form->getItemByPostVar('file')->setAlert($this->txt('sbm_sheet_missing'));
            }
        } elseif ($choice === 'ilias') {
            try {
                $new = (new IliasTemplateSource($this->dic))->copyFile(IliasFilePicker::selectedRefId($form), [SheetRepository::class, 'allowed'])['rid'];
            } catch (\Throwable) {
                $form->getItemByPostVar(IliasFilePicker::POSTVAR)->setAlert($this->txt('sbm_sheet_ilias_invalid'));
            }
        }
        if ($choice !== 'keep' && $new === '') {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        if ($new !== '') {
            if ($rid !== '') {
                $this->files()->remove($rid);
            }
            $rid = $new;
        }
        if ($rid === '') {
            $this->redirect('show');
        }
        $this->sheets()->save($sheet['id'] ?? 0, trim((string) $form->getInput('title')), $rid);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function download(): string
    {
        $this->files()->deliver($this->requested()['file_rid']);
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $sheet = $this->requested();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('sbm_sheet_delete_confirm'));
        $confirm->addItem(self::PARAM, (string) $sheet['id'], Html::e($sheet['title']));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $body = $this->dic->http()->request()->getParsedBody();
        $raw = is_array($body) ? ($body[self::PARAM] ?? null) : null;
        $sheet = $this->sheets()->get((int) (is_array($raw) ? ($raw[0] ?? 0) : ($raw ?? 0)));
        if ($sheet !== null) {
            $this->files()->remove($sheet['file_rid']);
            $this->sheets()->delete($sheet['id']);
            $this->success('sbm_sheet_deleted');
        }
        $this->redirect('show');
    }
}
