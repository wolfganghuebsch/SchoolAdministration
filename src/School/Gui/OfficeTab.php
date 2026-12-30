<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\PdfConverter;
use SchoolAdministration\School\ChangeLog;
use SchoolAdministration\School\OfficeDocument;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Schüler*innen › Fürs Sekretariat (user decision 2026-12-17): the changes
 * by hand per student as "value in the school computer → new value", as
 * Word or PDF, "Im Schulcomputer übernommen" per student. Views "Offen",
 * "Übernommen" and "Verlauf". Nothing is deleted automatically; "Verlauf
 * löschen" (with confirmation) removes only what was taken over.
 */
final class OfficeTab extends ConfigTab
{
    use SingleView;

    private const PARAM = 'xsa_off_sid';

    /** @var array<int, string> */
    private array $userNames = [];

    public function getId(): string
    {
        return 'office';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'done' => $this->donePage(),
            'history' => $this->historyPage(),
            'markDone' => $this->markDone(),
            'word' => $this->download(false),
            'pdf' => $this->download(true),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->openPage(),
        };
    }

    private function log(): ChangeLog
    {
        return $this->editor()->log();
    }

    /** "Offen | Übernommen | Verlauf" */
    private function modes(string $active): string
    {
        $modes = [];
        foreach (['show' => 'off_mode_open', 'done' => 'off_mode_done', 'history' => 'off_mode_history'] as $action => $key) {
            $modes[$this->txt($key)] = $this->link($action);
        }
        return '<p>' . $this->render($this->ui->viewControl()->mode($modes, $this->txt('mng_sub_office'))->withActive($this->txt($active))) . '</p>';
    }

    private function studentName(int $id): string
    {
        $student = $this->editor()->student($id);
        if ($student === null) {
            return $this->txt('off_student_gone');
        }
        $name = trim($student->lastName() . ', ' . $student->firstName(), ', ');
        $number = $student->get('key');
        $name .= $number !== '' ? ' (' . $number . ')' : '';
        return $this->editor()->isArchived($id) ? $name . ' – ' . $this->txt('off_archived') : $name;
    }

    /** Name with the class of the uploaded list (user decision 2026-12-27), the group may hold several classes. */
    private function studentHeading(int $id): string
    {
        $class = $this->editor()->student($id)?->get('class') ?? '';
        return $this->studentName($id) . ($class !== '' ? ' · ' . sprintf($this->txt('off_class'), $class) : '');
    }

    private function userName(int $id): string
    {
        return $this->userNames[$id] ??= $id > 0 ? \ilObjUser::_lookupFullname($id) : '';
    }

    private function shown(string $value): string
    {
        return $value !== '' ? $value : $this->txt('off_empty');
    }

    /**
     * @param array<string, array{old: string, new: string, user: int, changed: int}> $items
     */
    private function changeTable(array $items): string
    {
        $html = '<table class="table table-striped"><thead><tr><th>' . $this->e($this->txt('off_col_field')) . '</th><th>'
            . $this->e($this->txt('off_col_old')) . '</th><th>' . $this->e($this->txt('off_col_new')) . '</th><th>'
            . $this->e($this->txt('off_col_changed')) . '</th></tr></thead><tbody>';
        foreach ($items as $item => $c) {
            $html .= '<tr><td>' . $this->e($this->itemLabel((string) $item)) . '</td><td>' . $this->e($this->shown($c['old']))
                . '</td><td><strong>' . $this->e($this->shown($c['new'])) . '</strong></td><td>'
                . $this->e(sprintf($this->txt('off_by'), $this->userName($c['user']), date('d.m.Y H:i', $c['changed']))) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** @return array<int, array<string, array{old: string, new: string, user: int, changed: int}>> open changes, sorted by name */
    private function open(): array
    {
        $open = $this->log()->open();
        uksort($open, fn(int $a, int $b): int => strnatcasecmp($this->studentName($a), $this->studentName($b)));
        return $open;
    }

    private function openPage(): string
    {
        $html = Intro::html($this->plugin, 'off_info') . $this->modes('off_mode_open');
        $open = $this->open();
        if ($open === []) {
            return $html . $this->info($this->txt('off_none'));
        }
        $toolbar = $this->dic->toolbar();
        $toolbar->addComponent($this->ui->button()->standard($this->txt('off_word'), $this->link('word')));
        if (PdfConverter::isAvailable()) {
            $toolbar->addComponent($this->ui->button()->standard($this->txt('off_pdf'), $this->link('pdf')));
        }
        foreach ($open as $studentId => $items) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $studentId);
            $button = $this->ui->button()->standard($this->txt('off_mark_done'), $this->link('markDone'));
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $html .= $this->render($this->ui->panel()->standard(
                Html::e($this->studentHeading($studentId)),
                $this->ui->legacy($this->changeTable($items) . $this->render($button))
            ));
        }
        return $html;
    }

    private function markDone(): string
    {
        $id = $this->queryInt(self::PARAM);
        if ($id > 0 && isset($this->log()->open()[$id])) {
            $this->log()->markDone($id, ChangeLog::DONE_OFFICE, (int) $this->dic->user()->getId());
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('off_marked'), Html::e($this->studentName($id))), true);
        }
        $this->redirect('show');
    }

    private function donePage(): string
    {
        $html = Intro::html($this->plugin, 'off_done_info') . $this->modes('off_mode_done');
        $done = $this->log()->done();
        if ($done === []) {
            return $html . $this->info($this->txt('off_done_none'));
        }
        foreach ($done as $group) {
            $title = $this->studentHeading($group['student']) . ' – ' . sprintf(
                $this->txt($group['how'] === ChangeLog::DONE_LIST ? 'off_done_list' : 'off_done_by'),
                date('d.m.Y H:i', $group['done']),
                $this->userName($group['by'])
            );
            $html .= $this->render($this->ui->panel()->standard(Html::e($title), $this->ui->legacy($this->changeTable($group['items']))));
        }
        return $html;
    }

    private function historyPage(): string
    {
        $html = Intro::html($this->plugin, 'off_history_info') . $this->modes('off_mode_history');
        $rows = $this->log()->history();
        if ($rows === []) {
            return $html . $this->info($this->txt('off_history_none'));
        }
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('off_delete'), $this->link('confirmDelete')));
        $records = [];
        foreach ($rows as $r) {
            $state = $r['done'] === 0
                ? $this->txt('off_state_open')
                : sprintf($this->txt('off_state_' . (in_array($r['how'], [ChangeLog::DONE_LIST, ChangeLog::DONE_FILE, ChangeLog::DONE_REPLACED], true) ? $r['how'] : ChangeLog::DONE_OFFICE)), date('d.m.Y', $r['done']));
            $records[] = [
                'id' => (string) $r['id'],
                'data' => [
                    'changed' => ListTable::text(date('d.m.Y H:i', $r['changed'])),
                    'student' => ListTable::text($this->studentHeading($r['student'])),
                    'field' => ListTable::text($this->itemLabel($r['item'])),
                    'old' => ListTable::text($this->shown($r['old'])),
                    'new' => ListTable::text($this->shown($r['new'])),
                    'by' => ListTable::text($this->userName($r['user'])),
                    'state' => ListTable::text($state),
                ],
                'sort' => ['changed' => sprintf('%012d', $r['changed']) . sprintf('%010d', $r['id'])],
            ];
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_office_history', $this->txt('off_mode_history'), [
            'changed' => $column->text($this->txt('off_col_date')),
            'student' => $column->text($this->txt('off_col_student')),
            'field' => $column->text($this->txt('off_col_field')),
            'old' => $column->text($this->txt('off_col_before')),
            'new' => $column->text($this->txt('off_col_after')),
            'by' => $column->text($this->txt('off_col_by')),
            'state' => $column->text($this->txt('off_col_state')),
        ], $records, 100))->render();
    }

    private function confirmDelete(): string
    {
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('delete'));
        $confirm->setHeaderText($this->txt('off_delete_confirm'));
        $confirm->setConfirm($this->txt('off_delete'), $this->cmd('delete'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('history'));
        return $confirm->getHTML();
    }

    private function delete(): string
    {
        if ($this->dic->http()->request()->getMethod() !== 'POST') {
            $this->redirect('history');
        }
        $this->log()->deleteDone();
        $this->success('off_deleted');
        $this->redirect('history');
    }

    /** The open changes as Word or PDF (made on request, never stored). */
    private function download(bool $pdf): string
    {
        $open = $this->open();
        if ($open === []) {
            $this->redirect('show');
        }
        $sections = [];
        foreach ($open as $studentId => $items) {
            $rows = [];
            foreach ($items as $item => $c) {
                $rows[] = [$this->itemLabel((string) $item), $this->shown($c['old']), $this->shown($c['new'])];
            }
            $sections[] = ['heading' => $this->studentHeading($studentId), 'rows' => $rows];
        }
        $class = $this->editor()->ownClass();
        $group = $class['title'] ?? '';
        $title = sprintf($this->txt('off_doc_title'), $group);
        $common = OfficeDocument::commonClass(array_map(fn(int $id): string => $this->editor()->student($id)?->get('class') ?? '', array_keys($open)));
        if ($common !== '' && $common !== $group) {
            $title .= ' · ' . sprintf($this->txt('off_class'), $common);
        }
        $bytes = OfficeDocument::docx(
            $title,
            sprintf($this->txt('off_doc_subtitle'), date('d.m.Y H:i')),
            [$this->txt('off_col_field'), $this->txt('off_col_old'), $this->txt('off_col_new')],
            $sections
        );
        $name = LetterFile::name($this->txt('off_doc_file'), $common !== '' ? $common : $group, date('d.m.Y'));
        if ($pdf && PdfConverter::isAvailable()) {
            LetterFile::send($this->dic, (new PdfConverter())->toPdf($bytes, 'docx'), $name . '.pdf', 'application/pdf');
        }
        LetterFile::send($this->dic, $bytes, $name . '.docx', LetterFile::DOCX);
    }
}
