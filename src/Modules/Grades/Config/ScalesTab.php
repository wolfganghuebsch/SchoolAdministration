<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Config;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\ListUpload;
use SchoolAdministration\Modules\Grades\Data\GradeListImport;
use SchoolAdministration\Modules\Grades\Data\GradeScale;
use SchoolAdministration\Modules\Grades\Data\ScaleRepository;
use SchoolAdministration\Modules\Grades\Data\TemplateRepository;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Modules › Notenabfrage › Notenskalen: the grades a teacher may enter,
 * each with the number for the mean (e.g. "Schulnoten" 1+ … 6, "Punkte"
 * 15 … 0). Uploaded as CSV or xlsx (with the prompt for the user's own AI)
 * or edited by hand. An upload adds scales and replaces the grades of a
 * scale with the same name; it never deletes a scale.
 */
final class ScalesTab extends ConfigTab
{
    use ListUpload;

    private const NS = 'xsa_grd_scale';
    private const PARAM = 'grd_scale';

    public function getId(): string
    {
        return 'grdscales';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'upload' => $this->uploadPage(),
            'import' => $this->import(),
            'edit' => $this->render($this->scaleForm($this->requested())),
            'save' => $this->save(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->show(),
        };
    }

    private function repo(): ScaleRepository
    {
        return new ScaleRepository($this->dic->database());
    }

    private function show(): string
    {
        \SchoolAdministration\Modules\Grades\Data\GradeDefaults::ensure($this->dic->database(), $this->plugin);
        $html = Intro::html($this->plugin, 'grd_scales_info');
        $add = $this->ui->button()->standard($this->txt('grd_scale_add'), $this->link('edit'));
        $upload = $this->ui->button()->standard($this->txt('grd_scales_upload'), $this->link('upload'));
        $scales = $this->repo()->all();
        if ($scales === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('grd_scales_none'))->withButtons([$add, $upload]));
        }
        $records = [];
        foreach ($scales as $id => $scale) {
            $records[] = [
                'id' => (string) $id,
                'data' => [
                    'title' => ListTable::text($scale->title),
                    'grades' => ListTable::text(implode(', ', array_map(static fn(array $g): string => $g[0], $scale->grades))),
                ],
                'sort' => ['title' => mb_strtolower($scale->title)],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . '<p>' . $this->render([$add, $upload]) . '</p>'
            . (new ListTable('xsa_grd_scales', $this->txt('cfg_tab_grdscales'), [
                'title' => $column->text($this->txt('grd_scale_title')),
                'grades' => $column->text($this->txt('grd_scale_grades'))->withIsSortable(false),
            ], $records))
                ->withRowAction('edit', $this->lng('edit'), $this->link('edit'), self::NS)
                ->withRowAction('delete', $this->lng('delete'), $this->link('confirmDelete'), self::NS)
                ->render();
    }

    // ---------------------------------------------------------------------
    // Upload
    // ---------------------------------------------------------------------

    private function uploadForm(): \ilPropertyFormGUI
    {
        return $this->listUploadForm($this->txt('grd_scales_upload'), $this->txt('grd_scales_upload_info'), 'scales', 'import');
    }

    private function uploadPage(?\ilPropertyFormGUI $form = null): string
    {
        return ($form ?? $this->uploadForm())->getHTML()
            . $this->listPrompt('xsa_grd_scales_prompt', 'grades_scales_prompt', $this->txt('cfg_prompt_heading'), $this->txt('grd_scales_prompt_info'));
    }

    private function import(): string
    {
        $form = $this->uploadForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->uploadPage($form);
        }
        $table = $this->uploadedTable($form);
        $read = $table === null ? null : GradeListImport::scales($table);
        if ($read === null || $read['groups'] === []) {
            $this->failure($this->txt('grd_scales_file_invalid'));
            return $this->uploadPage($form);
        }
        $repo = $this->repo();
        foreach ($read['groups'] as $title => $grades) {
            $scale = $repo->findByTitle((string) $title) ?? new GradeScale(0, (string) $title, []);
            $scale->grades = $grades;
            $repo->save($scale);
        }
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->setOnScreenMessage('success', sprintf($this->txt('grd_scales_imported'), count($read['groups'])), true);
        if ($read['errors'] !== []) {
            $tpl->setOnScreenMessage('info', sprintf($this->txt('cfg_list_lines_skipped'), Html::e(implode(', ', $read['errors']))), true);
        }
        $this->redirect('show');
    }

    // ---------------------------------------------------------------------
    // Edit by hand
    // ---------------------------------------------------------------------

    private function requested(): ?GradeScale
    {
        $id = ListTable::getRequestedId(self::NS);
        return $this->repo()->get($id > 0 ? $id : $this->queryInt(self::PARAM));
    }

    private function scaleForm(?GradeScale $scale): \ILIAS\UI\Component\Input\Container\Form\Standard
    {
        $field = $this->ui->input()->field();
        $refinery = $this->dic->refinery();
        $this->ctrl->setParameter($this->gui, self::PARAM, $scale?->id ?? 0);
        $action = $this->formAction('save');
        $this->ctrl->setParameter($this->gui, self::PARAM, null);
        return $this->ui->input()->container()->form()->standard($action, [
            'scale' => $field->section([
                'title' => $field->text($this->txt('grd_scale_title'), $this->txt('grd_scale_title_info'))
                    ->withRequired(true)->withMaxLength(255)->withValue($scale?->title ?? ''),
                'grades' => $field->textarea($this->txt('grd_scale_grades'), $this->txt('grd_scale_grades_info'))
                    ->withRequired(true)->withValue($scale?->toLines() ?? '')
                    ->withAdditionalTransformation($refinery->custom()->constraint(
                        static fn($v): bool => GradeScale::parseLines((string) $v)['errors'] === [] && GradeScale::parseLines((string) $v)['grades'] !== [],
                        fn($txt, $v): string => sprintf($this->txt('grd_scale_grades_invalid'), implode(', ', GradeScale::parseLines((string) $v)['errors']))
                    )),
            ], $scale === null ? $this->txt('grd_scale_add') : $this->e($scale->title)),
        ]);
    }

    private function save(): string
    {
        $scale = $this->requested();
        $form = $this->scaleForm($scale);
        $data = $this->readForm($form);
        if ($data === null) {
            return $this->render($form);
        }
        $title = trim((string) ($data['scale']['title'] ?? ''));
        $grades = GradeScale::parseLines((string) ($data['scale']['grades'] ?? ''))['grades'];
        $scale ??= new GradeScale(0, $title, []);
        $scale->title = $title;
        $scale->grades = $grades;
        $this->repo()->save($scale);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function confirmDelete(): string
    {
        $scale = $this->requested();
        if ($scale === null) {
            $this->redirect('show');
        }
        $used = (new TemplateRepository($this->dic->database()))->usingScale($scale->id);
        if ($used !== []) {
            $this->failure($this->e(sprintf($this->txt('grd_scale_in_use'), implode(', ', $used))), true);
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $scale->id);
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('grd_scale_confirm_delete'));
        $confirm->addItem('id', (string) $scale->id, $this->e($scale->title));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        $scale = $this->requested();
        if ($scale !== null && (new TemplateRepository($this->dic->database()))->usingScale($scale->id) === []) {
            $this->repo()->delete($scale->id);
            $this->success('grd_scale_deleted');
        }
        $this->redirect('show');
    }
}
