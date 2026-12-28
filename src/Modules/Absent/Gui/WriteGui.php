<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use ILIAS\UI\Component\Symbol\Icon\Standard;
use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Modules\Absent\Data\SchoolFormRepository;
use SchoolAdministration\Modules\Absent\Data\Stage;
use SchoolAdministration\Modules\Absent\Data\StageRepository;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Procedure\ClassBookDays;
use SchoolAdministration\Modules\Absent\Procedure\LetterOffers;
use SchoolAdministration\Modules\Absent\Procedure\Procedure;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureLetter;
use SchoolAdministration\Modules\Absent\Procedure\ProcedureRepository;
use SchoolAdministration\Modules\PromoRisk\Gui\LettersGui as BlueLetters;
use SchoolAdministration\Modules\PromoRisk\StudentLetter;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\School\Gui\LetterTab;
use SchoolAdministration\School\Gui\OverviewRows;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\UI\ListTable;

/**
 * "Brief schreiben" (user decision 2026-12-27, after a sketch): the student
 * is chosen first, then every letter that fits the Bildungsgang: the free
 * letter of the class teacher, the absence letters for the age, and for
 * full-time classes the blue letter. Always one letter for one student.
 */
final class WriteGui extends AbsentPage
{
    public const COMMANDS = ['absWrite', 'absWriteLetter', 'absWriteAge'];
    /** Commands of the free letter, shown inside the entry (LetterTab). */
    private const FREE = 'letter_';
    /** Student of this entry; posted by the start page, then in the links. */
    public const P_STUDENT = 'xsa_stu';
    private const P_STAGE = 'xsa_wstage';
    private const P_ADULT = 'xsa_adult';

    private ProcedureRepository $procedures;
    private StageRepository $stages;

    public function __construct(\ilSchoolAdministrationEntryGUI $gui, \ilPlugin $plugin)
    {
        parent::__construct($gui, $plugin);
        $this->procedures = new ProcedureRepository($this->dic->database());
        $this->stages = new StageRepository($this->dic->database());
    }

    public static function handles(string $command): bool
    {
        return in_array($command, self::COMMANDS, true) || str_starts_with($command, self::FREE);
    }

    public function execute(string $command): string
    {
        // letters of a leaver can still be filed and opened
        $student = $this->requireStudent(str_starts_with($command, self::FREE . 'filed'));
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $student->id);
        return match (true) {
            str_starts_with($command, self::FREE) => $this->freeLetter($student, substr($command, strlen(self::FREE))),
            $command === 'absWriteLetter' => $this->openLetter($student),
            $command === 'absWriteAge' => $this->saveAge($student),
            default => $this->choose($student),
        };
    }

    private function requireStudent(bool $archivedToo): Student
    {
        $http = $this->dic->http()->wrapper();
        $int = $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->int(), $this->dic->refinery()->always(0)]);
        $id = match (true) {
            $http->post()->has(self::P_STUDENT) => $http->post()->retrieve(self::P_STUDENT, $int),
            $http->query()->has(self::P_STUDENT) => $http->query()->retrieve(self::P_STUDENT, $int),
            default => ListTable::getRequestedId(StudentListGui::NS),
        };
        $all = $id > 0 ? $this->students->byClass($this->entryId, $this->columnMap($this->schoolClass())) : [];
        foreach ($all as $s) {
            if ($s->id === $id && ($s->present || $archivedToo)) {
                return $s;
            }
        }
        $this->message('failure', $this->txt('abs_write_choose'), true);
        $this->redirect('absCases');
    }

    private function toCompany(): bool
    {
        return !FullTime::isFullTime($this->dic->database(), $this->objId());
    }

    private static function name(Student $s): string
    {
        return trim($s->firstName() . ' ' . $s->lastName());
    }

    // ---------------------------------------------------------------------
    // The letters to choose from
    // ---------------------------------------------------------------------

    private function choose(Student $student): string
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/overview.css');
        $company = $this->toCompany();
        $minor = $student->isMinorOn(new \DateTimeImmutable('today'));
        $html = '<h3>' . $this->e(sprintf($this->txt('abs_write_for'), self::name($student))) . '</h3>';
        if (!$company && $minor === null) {
            // no birth date: which letters fit depends on it
            return $html . $this->ageBox($student, null);
        }
        if (!$company && $student->birthDate() === null) {
            $html .= $this->ageBox($student, $minor);
        }
        $case = $this->procedures->openFor($this->entryId, $student->id);
        $rows = [$this->freeRow($student, $company, $minor), ...$this->absenceRows($student, $case, $company, $minor ?? true)];
        $blue = $this->blueRow($student);
        if ($blue !== null) {
            $rows[] = $blue;
        }
        // who is missing in the list is said once, in the first row
        $line = $this->recipientLine($student, $company, $minor);
        $days = count(ClassBookDays::forStudent($this->dic->database(), $this->objId(), $this->entryId, $student)->unexcused);
        if ($days > 0) {
            $line = trim($line . ' ' . sprintf($this->txt($days === 1 ? 'abs_write_book_day' : 'abs_write_book_days'), $days));
        }
        $html .= ($line !== '' ? '<p>' . $this->e($line) . '</p>' : '')
            . '<div class="xsa-ov">' . $this->render($this->ui->panel()->standard($this->txt('abs_write_which'), $this->ui->legacy(OverviewRows::list($rows)))) . '</div>';
        $filed = $this->letterTab($student)?->filed();
        $files = $filed?->rows() ?? [];
        if ($files !== []) {
            $html .= '<div class="xsa-ov" style="margin-top:1.5em">' . $this->render($this->ui->panel()->standard($this->txt('ltr_filed'), $this->ui->legacy(OverviewRows::list($files)))) . '</div>';
        }
        $buttons = $filed !== null ? [$filed->button('absWrite', true)] : [];
        // a talk or a note without a letter still finds its procedure
        $buttons[] = $this->ui->button()->standard(
            $this->txt($case !== null ? 'abs_case_open_action' : 'abs_write_no_letter'),
            $this->ctrl->getLinkTarget($this->gui, 'absCaseFor')
        );
        return $html . '<p>' . $this->render($buttons) . '</p>';
    }

    private function recipientLine(Student $student, bool $company, ?bool $minor): string
    {
        if ($company) {
            $name = $student->get('c_name');
            return $name !== '' ? sprintf($this->txt('abs_write_to_company'), $name) : '';
        }
        if ($minor !== false && $student->parent(1) === null && $student->parent(2) === null) {
            return '';
        }
        return $minor === false ? sprintf($this->txt('abs_write_to_student'), self::name($student)) : $this->txt('abs_write_to_parents');
    }

    private function icon(string $name): string
    {
        return $this->render($this->ui->symbol()->icon()->standard($name, '', 'medium'));
    }

    private function row(string $icon, string $title, string $detail, string $link, bool $next = false): string
    {
        return OverviewRows::todo($this->icon($icon), $title, $detail, $next ? $this->txt('abs_write_next') : '', $next, $link);
    }

    /** Who has no address in the list gets the way to the list instead. */
    private function freeRow(Student $student, bool $company, ?bool $minor): string
    {
        $missing = match (true) {
            $this->listStudentId($student) === 0 => 'abs_write_not_in_list',
            $company && $student->get('c_name') === '' => 'abs_write_no_company',
            !$company && $minor !== false && $student->parent(1) === null && $student->parent(2) === null => 'abs_write_no_parents',
            default => null,
        };
        return $this->row(
            Standard::MAIL,
            $this->txt('abs_write_free'),
            $this->txt($missing ?? 'abs_write_free_info'),
            $missing !== null ? ReturnTo::link($this->gui, 'classes_show', 'absCases') : $this->ctrl->getLinkTarget($this->gui, self::FREE . 'show')
        );
    }

    /** @return list<string> */
    private function absenceRows(Student $student, ?Procedure $case, bool $company, bool $minor): array
    {
        $topic = $this->txt('abs_write_absence');
        $formId = $this->schoolClass()->formId;
        $group = $minor ? Stage::MINOR : Stage::ADULT;
        $stages = $this->stages->forForm($formId, $group);
        $letters = $case !== null ? $this->procedures->letters($case) : [];
        $offers = LetterOffers::of($stages, $letters, $case !== null && !$company ? LetterOffers::next($stages, $letters, $group) : 0, $company);
        if ($offers === []) {
            $link = ConfigLink::to('absforms_show');
            $text = sprintf($this->txt('abs_case_no_steps'), (string) (new SchoolFormRepository($this->dic->database()))->title($formId));
            return [$this->row(Standard::EXC, $topic, $text . ($link === null ? ' ' . $this->txt('abs_case_missing_ask') : ''), (string) $link)];
        }
        $rows = [];
        foreach ($offers as $offer) {
            $sent = $offer['letter']?->sentDay()?->format('d.m.Y') ?? '';
            $detail = match (true) {
                $case?->status === Procedure::PAUSED => $this->txt('abs_write_paused'),
                $offer['state'] === LetterOffers::DRAFT => $this->txt('abs_write_draft'),
                $offer['state'] === LetterOffers::SENT => sprintf($this->txt('abs_write_sent'), $sent),
                $offer['state'] === LetterOffers::AGAIN => sprintf($this->txt('abs_write_again'), $sent),
                default => $this->txt('abs_write_absence_info'),
            };
            $this->ctrl->setParameter($this->gui, self::P_STAGE, $offer['stage']->id);
            $rows[] = $this->row(Standard::EXC, $topic . ': ' . $offer['stage']->title, $detail, $this->ctrl->getLinkTarget($this->gui, 'absWriteLetter'), $offer['next']);
            $this->ctrl->setParameter($this->gui, self::P_STAGE, null);
        }
        return $rows;
    }

    private function blueRow(Student $student): ?string
    {
        $blue = StudentLetter::find($this->dic->database(), $this->plugin, $this->objId(), $this->gui->getRefId(), (int) $this->dic->user()->getId(), $student->key);
        if ($blue === null) {
            return null;
        }
        $title = $this->txt('pr_file_name');
        if ($blue['entry'] === 0) {
            return $this->row(Standard::NOTA, $title, $this->txt('abs_write_blue_none'), $this->ctrl->getLinkTargetByClass(\ilObjSchoolAdministrationGUI::class, 'addEntry'));
        }
        // the same page class for another entry: its own parameters, then back to this one
        $this->ctrl->setParameter($this->gui, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $blue['entry']);
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, null);
        if ($blue['level'] !== '') {
            $this->ctrl->setParameter($this->gui, BlueLetters::P_STUDENT, $blue['student']);
        }
        $link = $this->ctrl->getLinkTarget($this->gui, $blue['level'] !== '' ? 'prLetter' : 'prShow');
        $this->ctrl->setParameter($this->gui, BlueLetters::P_STUDENT, null);
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $student->id);
        $this->ctrl->setParameter($this->gui, \ilSchoolAdministrationEntryGUI::PARAM_ENTRY, $this->entryId);
        return $this->row(
            Standard::NOTA,
            $title,
            $blue['level'] !== '' ? sprintf($this->txt('abs_write_blue_level'), $blue['level']) : $this->txt('abs_write_blue_no_level'),
            $link
        );
    }

    // ---------------------------------------------------------------------
    // Minor or adult (only without a birth date)
    // ---------------------------------------------------------------------

    /** @param ?bool $minor as chosen by hand, null: not yet (a slip can be corrected here) */
    private function ageBox(Student $student, ?bool $minor): string
    {
        $buttons = [];
        foreach ([1 => 'abs_age_btn_adult', 0 => 'abs_age_btn_minor'] as $value => $key) {
            if ($minor === ($value === 0)) {
                continue;
            }
            $this->ctrl->setParameter($this->gui, self::P_ADULT, $value);
            $buttons[] = $this->ui->button()->standard($this->txt($key), $this->ctrl->getLinkTarget($this->gui, 'absWriteAge'));
        }
        $this->ctrl->setParameter($this->gui, self::P_ADULT, null);
        $text = $minor === null
            ? sprintf($this->txt('abs_age_choose'), self::name($student))
            : sprintf($this->txt('abs_age_chosen'), $this->txt($minor ? 'abs_minor' : 'abs_adult'));
        return $this->render($this->ui->messageBox()->info($this->e($text))->withButtons($buttons));
    }

    private function queryInt(string $name): ?int
    {
        $query = $this->dic->http()->wrapper()->query();
        $value = $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : '';
        return ctype_digit($value) ? (int) $value : null;
    }

    private function saveAge(Student $student): string
    {
        $adult = $this->queryInt(self::P_ADULT);
        if ($adult !== null && $student->birthDate() === null) {
            $this->students->setAdult($this->entryId, $student->id, $adult === 1);
        }
        $this->redirect('absWrite');
    }

    // ---------------------------------------------------------------------
    // Go on with the chosen letter
    // ---------------------------------------------------------------------

    /** A draft or a sent letter is opened, else the form of a new one. */
    private function openLetter(Student $student): string
    {
        $stage = $this->stages->get($this->queryInt(self::P_STAGE) ?? 0);
        if ($stage === null || !$stage->isLetter() || $stage->formId !== $this->schoolClass()->formId) {
            $this->redirect('absWrite');
        }
        $case = $this->procedures->openFor($this->entryId, $student->id);
        if ($case !== null && $case->status === Procedure::PAUSED) {
            $this->ctrl->setParameter($this->gui, CasesGui::P_CASE, $case->id);
            $this->redirect('absCase');
        }
        $offer = $case === null ? null : LetterOffers::of([$stage], $this->procedures->letters($case), 0, $this->toCompany())[0];
        if ($offer !== null && $offer['letter'] instanceof ProcedureLetter && in_array($offer['state'], [LetterOffers::DRAFT, LetterOffers::SENT], true)) {
            $this->ctrl->setParameter($this->gui, CasesGui::P_LETTER, $offer['letter']->id);
            $this->redirect('absLetter');
        }
        // the procedure is only made together with the letter (CasesGui): looking around leaves nothing behind
        $this->ctrl->setParameter($this->gui, CasesGui::P_STAGE, $stage->id);
        $this->redirect('absLetterNew');
    }

    /** The student in the list of the class ("Schüler*innen"), 0 if not there; filed letters also of a leaver. */
    private function listStudentId(Student $student, bool $archivedToo = false): int
    {
        return (new ClassData($this->dic->database(), $this->objId()))->idOf($student, $archivedToo);
    }

    private function letterTab(Student $student, bool $archivedToo = false): ?LetterTab
    {
        $id = $this->listStudentId($student, $archivedToo);
        $minor = $student->isMinorOn(new \DateTimeImmutable('today'));
        return $id === 0 ? null : LetterTab::forStudent($this->gui, $this->gui->getPlugin(), $id, $minor !== false, 'absWrite');
    }

    /** "Fertigen Brief ablegen" on the page of an absence letter. */
    public function filedButton(Student $student): ?\ILIAS\UI\Component\Button\Standard
    {
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $student->id);
        $button = $this->letterTab($student, true)?->filed()->button('absLetter');
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, null);
        return $button;
    }

    private function freeLetter(Student $student, string $action): string
    {
        $tab = $this->letterTab($student, str_starts_with($action, 'filed'));
        if ($tab === null) {
            $this->redirect('absWrite');
        }
        return $tab->execute($action !== '' ? $action : 'show');
    }
}
