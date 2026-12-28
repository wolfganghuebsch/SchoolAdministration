<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\UI\ListTable;

/**
 * The student list of step "2. Daten": search, contact data, archive by
 * hand ("Archivieren", also for several rows) and the archive view with
 * "Zurückholen". Archived students keep their cases; new lists still
 * update their data.
 */
final class StudentListGui extends AbsentPage
{
    public const COMMANDS = ['absArchive', 'absRestore'];
    public const NS = 'xsa_absstud';
    private const SEARCH = 'abs_q';
    private const ARCHIVE = 'abs_arch';

    public function execute(string $command): string
    {
        $archive = $command === 'absArchive';
        $ids = ListTable::getRequestedIds(self::NS);
        if (in_array('ALL_OBJECTS', $ids, true)) {
            // "select all" of the table: every student of the current view
            $ids = array_map(
                static fn(Student $s): string => (string) $s->id,
                array_filter($this->students->byClass($this->entryId, []), static fn(Student $s): bool => $s->present === $archive)
            );
        }
        $done = $this->students->setArchived($this->entryId, array_map('intval', $ids), $archive);
        if ($done > 0) {
            $this->classes->touch($this->entryId);
            $this->message('success', sprintf($this->txt($archive ? 'abs_archived' : 'abs_restored'), $done), true);
        }
        if (!$archive) {
            $this->ctrl->setParameter($this->gui, self::ARCHIVE, 1);
        }
        $this->redirect('absData');
    }

    public function isArchiveView(): bool
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has(self::ARCHIVE) && $query->retrieve(self::ARCHIVE, $this->dic->refinery()->kindlyTo()->int()) === 1;
    }

    /** Search line in the toolbar and the table (active students, or the archive). */
    public function html(): string
    {
        $archive = $this->isArchiveView();
        $class = $this->schoolClass();
        $all = $this->students->byClass($this->entryId, $this->columnMap($class));
        $students = array_values(array_filter($all, static fn(Student $s): bool => $s->present !== $archive));
        $search = $this->search();
        $this->searchToolbar($search, $archive);
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $students = array_values(array_filter($students, static fn(Student $s): bool => str_contains(
                mb_strtolower($s->lastName() . ' ' . $s->firstName() . ' ' . $s->firstName() . ' ' . $s->lastName()),
                $needle
            )));
        }
        $archived = $this->students->count($this->entryId, true);
        if ($archive) {
            $switch = $this->ui->button()->standard($this->txt('abs_archive_back'), $this->ctrl->getLinkTarget($this->gui, 'absData'));
        } else {
            $this->ctrl->setParameter($this->gui, self::ARCHIVE, 1);
            $switch = $this->ui->button()->standard(sprintf($this->txt('abs_archive_show'), $archived), $this->ctrl->getLinkTarget($this->gui, 'absData'));
            $this->ctrl->setParameter($this->gui, self::ARCHIVE, null);
        }
        $html = '';
        if ($archive || $archived > 0) {
            $html .= '<p>' . $this->render($switch) . '</p>';
        }
        if ($archive && $students === [] && $search === '') {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('abs_archive_empty')));
        }
        return $html . $this->table($students, $search, $archive);
    }

    /** @param list<Student> $students */
    private function table(array $students, string $search, bool $archive): string
    {
        $today = new \DateTimeImmutable('today');
        $running = array_map(
            static fn(\SchoolAdministration\Modules\Absent\Procedure\Procedure $p): int => $p->studentId,
            (new \SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository($this->dic->database()))
                ->running($this->entryId)
        );
        $records = [];
        foreach ($students as $s) {
            $birth = $s->birthDate();
            $minor = $s->isMinorOn($today);
            $contact = array_filter([$s->get('phone'), $s->get('mobile'), $s->get('email')]);
            $parents = [];
            foreach ([1, 2] as $n) {
                $p = $s->parent($n);
                if ($p !== null) {
                    $parents[] = trim($p['first_name'] . ' ' . $p['last_name']) . ($p['phone'] . $p['mobile'] !== '' ? ': ' . implode(', ', array_filter([$p['phone'], $p['mobile']])) : '');
                }
            }
            $records[] = [
                'id' => (string) $s->id,
                'data' => [
                    'name' => ListTable::text($s->lastName() . ', ' . $s->firstName()),
                    'birth' => ListTable::text($birth !== null ? $birth->format('d.m.Y') : '–'),
                    'age' => ListTable::text($this->txt($minor === null ? 'abs_age_unknown' : ($minor ? 'abs_minor' : 'abs_adult'))),
                    'contact' => ListTable::multiline(implode("\n", $contact)),
                    'parents' => ListTable::multiline(implode("\n", $parents)),
                ],
                'sort' => [
                    'name' => mb_strtolower($s->lastName() . ' ' . $s->firstName()),
                    'birth' => $birth?->format('Y-m-d') ?? '',
                ],
                // only a running procedure can be opened
                'disabled' => in_array($s->id, $running, true) ? [] : ['caseOpen'],
            ];
        }
        $column = $this->ui->table()->column();
        $title = $this->txt($archive ? 'abs_archive' : 'abs_students');
        if ($search !== '') {
            $title .= ' – ' . sprintf($this->txt('abs_students_found'), $this->e($search));
        }
        $table = new ListTable($archive ? 'xsa_abs_archive' : 'xsa_abs_students', $title, [
            'name' => $column->text($this->txt('abs_student')),
            'birth' => $column->text($this->txt('abs_col_birth_date')),
            'age' => $column->text($this->txt('abs_age')),
            'contact' => $column->text($this->txt('abs_contact_data')),
            'parents' => $column->text($this->txt('abs_parents')),
        ], $records, 100);
        $action = $archive ? 'absRestore' : 'absArchive';
        if (!$archive) {
            $table = $table->withRowAction('write', $this->txt('ltr_write'), $this->ctrl->getLinkTarget($this->gui, 'absWrite'), self::NS)
                ->withRowAction('caseOpen', $this->txt('abs_case_open_action'), $this->ctrl->getLinkTarget($this->gui, 'absCaseFor'), self::NS);
        }
        return $table->withStandardAction(
            $action,
            $this->txt($archive ? 'abs_restore' : 'abs_archive_action'),
            $this->ctrl->getLinkTarget($this->gui, $action),
            self::NS
        )->render();
    }

    private function search(): string
    {
        $wrapper = $this->dic->http()->wrapper();
        $string = $this->dic->refinery()->kindlyTo()->string();
        $value = $wrapper->post()->has(self::SEARCH) ? $wrapper->post()->retrieve(self::SEARCH, $string)
            : ($wrapper->query()->has(self::SEARCH) ? $wrapper->query()->retrieve(self::SEARCH, $string) : '');
        return mb_substr(trim($value), 0, 100);
    }

    private function searchToolbar(string $search, bool $archive): void
    {
        $toolbar = $this->dic->toolbar();
        $this->ctrl->setParameter($this->gui, self::ARCHIVE, $archive ? 1 : null);
        $toolbar->setFormAction($this->ctrl->getFormAction($this->gui, 'absData'));
        $this->ctrl->setParameter($this->gui, self::ARCHIVE, null);
        $input = new \ilTextInputGUI($this->txt('abs_search'), self::SEARCH);
        $input->setValue($search);
        $input->setSize(25);
        $toolbar->addInputItem($input, true);
        $toolbar->addFormButton($this->txt('abs_search_button'), 'absData');
    }
}
