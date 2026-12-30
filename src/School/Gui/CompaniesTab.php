<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\Contacts;
use SchoolAdministration\School\FreeLetter;
use SchoolAdministration\School\Record;
use SchoolAdministration\School\TrainerName;
use SchoolAdministration\School\FirstNames;
use SchoolAdministration\School\TrainerSalutations;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Betriebe" (user decision 2026-12-17): the companies of the active
 * students with their trainer, taken from the records; a company with
 * several trainees is one row and gets one mail (Bcc, ILIAS mail editor).
 * Only shown if there are companies.
 */
final class CompaniesTab extends ConfigTab
{
    use SingleView;

    private const NS = 'xsa_cmp';
    /** A company in the single view: the id of its first trainee (stays when the name changes). */
    private const PARAM = 'xsa_cmp_sid';

    public function getId(): string
    {
        return 'companies';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'mail' => $this->mail(false),
            'mailAll' => $this->mail(true),
            'letter' => $this->letter(),
            'edit' => $this->editPage(),
            'save', 'saveNext' => $this->save($action),
            'salutations' => $this->saveSalutations(),
            default => $this->show(),
        };
    }

    /** @return list<array{id: string, name: string, contact: string, phone: string, email: string, city: string, students: list<int>, trainees: list<string>}> */
    private function rows(): array
    {
        return Contacts::companies((new ClassData($this->dic->database(), $this->gui->getSchoolObjId()))->students());
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'cmp_info');
        $rows = $this->rows();
        if ($rows === []) {
            return $html . $this->info($this->txt('cmp_none'));
        }
        $html .= $this->salutationBox();
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('cmp_mail_all'), $this->link('mailAll')));
        $list = [];
        foreach ($rows as $r) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $r['students'][0]);
            $link = $this->link('edit');
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $list[] = ['id' => $r['id'], 'name' => $r['name'] !== '' ? $r['name'] : $r['contact'], 'link' => $link, 'cells' => [
                'contact' => ['value' => $r['contact']],
                'phone' => ['value' => $r['phone']],
                'email' => ['value' => $r['email'] !== '' ? $r['email'] : $this->txt('mail_address_missing')],
                'trainees' => ['value' => implode(', ', $r['trainees'])],
            ]];
        }
        usort($list, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        // the single view steps through the companies in this order
        ListTable::rememberOrder('xsa_companies', array_map(static fn(array $r): string => $r['id'], $list));
        Sheet::assets($this->plugin);
        return $html
            . '<form method="post" action="' . $this->e($this->formAction('mail')) . '">'
            . Sheet::table([
                'contact' => $this->txt('cmp_col_contact'),
                'phone' => $this->txt('par_col_phone'),
                'email' => $this->txt('par_col_email'),
                'trainees' => $this->txt('cmp_col_trainees'),
            ], $list, self::NS, $this->txt('cmp_col_name'))
            . '<div class="xsa-sheet-actions">' . $this->e($this->txt('grid_ticked')) . ' '
            . Sheet::button($this->cmd('mail'), $this->txt('mail_write'), true) . ' '
            . Sheet::button($this->cmd('letter'), $this->txt('ltr_write'), true) . '</div>'
            . '</form>';
    }

    private function salutations(): TrainerSalutations
    {
        return $this->salutations ??= new TrainerSalutations($this->dic->database());
    }

    private ?TrainerSalutations $salutations = null;

    /** Salutation column of the list for a company (the first trainee that has one). */
    private function explicit(array $company): string
    {
        foreach ($company['students'] as $id) {
            $value = $this->editor()->student($id)?->get('c_contact_salutation') ?? '';
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * Trainers whose salutation is not known (user decision 2026-12-27):
     * the teacher chooses once (a proposal from the first name is preselected); kept per company and
     * trainer, also after a new list.
     *
     * @return list<array{id: string, name: string, contact: string, students: list<int>, clear: bool}>
     */
    public function openTrainers(): array
    {
        $open = [];
        foreach ($this->rows() as $r) {
            if ($r['contact'] !== '' && $this->salutations()->isOpen($r['name'], $r['contact'], $this->explicit($r))) {
                $r['clear'] = $this->salutations()->name($r['name'], $r['contact'])->clear;
                $open[] = $r;
            }
        }
        usort($open, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $open;
    }

    /** The short list "Ausbilder*innen ohne Anrede" with Herr / Frau / neutral; '' if there is none. */
    public function salutationBox(): string
    {
        $open = $this->openTrainers();
        if ($open === []) {
            return '';
        }
        $rows = [];
        $proposals = 0;
        foreach ($open as $r) {
            // a proposal from the first name is only preselected; it counts once saved (user decision 2026-12-27)
            $proposal = $r['clear'] ? FirstNames::genderOf($this->salutations()->name($r['name'], $r['contact'])->first) : '';
            $proposals += $proposal !== '' ? 1 : 0;
            $this->ctrl->setParameter($this->gui, self::PARAM, $r['students'][0]);
            $link = $this->link('edit');
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $options = $r['clear']
                ? ['' => 'cmp_sal_choose', Student::MALE => 'cmp_sal_male', Student::FEMALE => 'cmp_sal_female', TrainerSalutations::NEUTRAL => 'cmp_sal_neutral']
                : ['' => 'cmp_sal_choose', TrainerSalutations::NEUTRAL => 'cmp_sal_neutral'];
            $select = '<select class="form-control xsa-sal-select" name="xsa_sal[' . $this->e($r['id']) . ']"'
                . ' aria-label="' . $this->e($r['contact']) . '">';
            foreach ($options as $value => $key) {
                $select .= '<option value="' . $this->e($value) . '"' . ($value !== '' && $value === $proposal ? ' selected="selected"' : '') . '>'
                    . $this->e($this->txt($key)) . '</option>';
            }
            $select .= '</select>';
            $rows[] = ['id' => $r['id'], 'name' => $r['name'] !== '' ? $r['name'] : $r['contact'], 'link' => $link, 'cells' => [
                'contact' => ['value' => $r['contact']],
                'choice' => ['value' => '', 'html' => $select
                    . ($r['clear'] ? '' : '<div class="small">' . $this->e($this->txt('cmp_sal_unclear')) . '</div>')
                    . ($proposal !== '' ? '<div class="small">' . $this->e($this->txt('cmp_sal_proposal')) . '</div>' : '')],
            ]];
        }
        Sheet::assets($this->plugin);
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        return '<h3>' . $this->e(sprintf($this->txt('cmp_sal_title'), count($open))) . '</h3>'
            . '<p>' . $this->e($proposals > 0 ? sprintf($this->txt('cmp_sal_info_proposals'), $proposals) : $this->txt('cmp_sal_info')) . '</p>'
            . '<form method="post" action="' . $this->e($this->formAction('salutations')) . '">'
            . Sheet::table(['contact' => $this->txt('cmp_col_contact'), 'choice' => $this->txt('cmp_sal_col')], $rows, null, $this->txt('cmp_col_name'))
            . '<div class="xsa-sheet-actions">' . Sheet::button($this->cmd('salutations'), $this->txt('cmp_sal_save'), true) . '</div>'
            . '</form>';
    }

    /** Saves the chosen salutations; back to "Lücken finden" inside a consultation day, else to the list. */
    private function saveSalutations(): never
    {
        $post = $this->dic->http()->wrapper()->post();
        $chosen = $post->has('xsa_sal')
            ? $post->retrieve('xsa_sal', $this->dic->refinery()->kindlyTo()->dictOf($this->dic->refinery()->kindlyTo()->string()))
            : [];
        $count = 0;
        foreach ($this->openTrainers() as $r) {
            $value = (string) ($chosen[$r['id']] ?? '');
            $allowed = $r['clear'] ? [Student::MALE, Student::FEMALE, TrainerSalutations::NEUTRAL] : [TrainerSalutations::NEUTRAL];
            if (in_array($value, $allowed, true)) {
                $this->salutations()->choose($r['name'], $r['contact'], $value, (int) $this->dic->user()->getId());
                $count++;
            }
        }
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', sprintf($this->txt('cmp_sal_saved'), $count), true);
        if ($this->gui instanceof \ilSchoolAdministrationEntryGUI) {
            $this->ctrl->redirect($this->gui, 'gaps_show');
        }
        $this->redirect('show');
    }

    /** @return list<string> first trainee of each company, in the order of the list */
    private function order(): array
    {
        $first = [];
        foreach ($this->rows() as $r) {
            $first[$r['id']] = (string) $r['students'][0];
        }
        $last = array_values(array_filter(array_map(static fn(string $id): ?string => $first[$id] ?? null, ListTable::lastOrder('xsa_companies'))));
        return self::viewOrder(array_values($first), $last);
    }

    /** @return array{id: string, name: string, contact: string, phone: string, email: string, city: string, students: list<int>, trainees: list<string>}|null the company of a trainee */
    private function companyOf(int $studentId): ?array
    {
        foreach ($this->rows() as $r) {
            if (in_array($studentId, $r['students'], true)) {
                return $r;
            }
        }
        return null;
    }

    /** The company of the request (row of the list or single view), null if none. */
    private function requested(): ?array
    {
        $id = (string) (ListTable::getRequestedIds(self::NS)[0] ?? '');
        if ($id !== '') {
            foreach ($this->rows() as $r) {
                if ($r['id'] === $id) {
                    return $r;
                }
            }
            return null;
        }
        return $this->companyOf($this->queryInt(self::PARAM));
    }

    /**
     * Value of each field shown for the company: the first one that is not empty.
     *
     * @return array<string, string>
     */
    private function values(array $company): array
    {
        $map = $this->editor()->map();
        $values = array_fill_keys(Record::COMPANY, '');
        foreach ($company['students'] as $id) {
            $student = $this->editor()->student($id);
            foreach (Record::COMPANY as $field) {
                if ($student !== null && $values[$field] === '') {
                    $values[$field] = Record::value($student->row, $map, $field);
                }
            }
        }
        return $values;
    }

    private function companyForm(array $company, bool $hasNext): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $company['students'][0]);
        $form->setFormAction($this->formAction('save'));
        $form->setTitle(Html::e($company['name'] !== '' ? $company['name'] : $company['contact']));
        $form->setDescription(sprintf($this->txt('cmp_edit_info'), Html::e(implode(', ', $company['trainees']))));
        foreach ($this->values($company) as $field => $value) {
            $input = new \ilTextInputGUI($this->txt('cmp_field_' . $field), self::postVar($field));
            $input->setMaxLength(1000);
            $input->setValue($value);
            $form->addItem($input);
        }
        // salutation of the trainer, only where neither the list nor the field says it
        if ($company['contact'] !== '' && ($trainer = TrainerName::parse($company['contact'], $this->explicit($company)))->clear && $trainer->isOpen()) {
            $select = new \ilSelectInputGUI($this->txt('cmp_sal_col'), 'xsa_trainer_sal');
            $select->setOptions([
                '' => $this->txt('cmp_sal_choose'),
                Student::MALE => $this->txt('cmp_sal_male'),
                Student::FEMALE => $this->txt('cmp_sal_female'),
                TrainerSalutations::NEUTRAL => $this->txt('cmp_sal_neutral'),
            ]);
            $select->setValue($this->salutations()->chosen($company['name'], $company['contact']));
            $select->setInfo($this->txt('cmp_sal_field_info'));
            $form->addItem($select);
        }
        $this->addSaveButtons($form, $hasNext);
        return $form;
    }

    private function editPage(?\ilPropertyFormGUI $form = null): string
    {
        $this->keepGaps();
        $company = $this->requested();
        if ($company === null) {
            $this->redirect('show');
        }
        $order = $this->order();
        $current = (string) $company['students'][0];
        $this->navigation($order, $current, 'edit', self::PARAM);
        return ($form ?? $this->companyForm($company, self::nextId($order, $current) !== null))->getHTML();
    }

    /** Only the changed fields, for all trainees of the company (each logged per student). */
    private function save(string $action): string
    {
        $this->keepGaps();
        $company = $this->requested();
        if ($company === null) {
            $this->redirect('show');
        }
        $order = $this->order();
        $current = (string) $company['students'][0];
        $next = self::nextId($order, $current);
        $form = $this->companyForm($company, $next !== null);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->editPage($form);
        }
        $shown = $this->values($company);
        $changed = array_filter(self::readItems($form, Record::COMPANY), static fn(string $v, string $f): bool => $v !== $shown[$f], ARRAY_FILTER_USE_BOTH);
        $sal = $form->getItemByPostVar('xsa_trainer_sal');
        if ($sal !== null && (string) $form->getInput('xsa_trainer_sal') !== $this->salutations()->chosen($company['name'], $company['contact'])) {
            $this->salutations()->choose($company['name'], $company['contact'], (string) $form->getInput('xsa_trainer_sal'), (int) $this->dic->user()->getId());
        }
        $count = 0;
        if ($changed !== []) {
            foreach ($company['students'] as $id) {
                $student = $this->editor()->student($id);
                if ($student !== null) {
                    $count += $this->editor()->save($student, $changed);
                }
            }
        }
        $this->savedMessage($count);
        $this->afterSave($action, self::PARAM, $current, $next);
    }

    /** "Brief schreiben" to the ticked companies. */
    private function letter(): never
    {
        LetterTab::open($this->gui, $this->plugin, FreeLetter::COMPANY, MailLink::chosen(self::NS, array_column($this->rows(), 'id')), $this->cmd('show'));
    }

    private function mail(bool $all): never
    {
        $rows = [];
        foreach ($this->rows() as $r) {
            $rows[$r['id']] = $r;
        }
        $ids = $all ? array_keys($rows) : MailLink::chosen(self::NS, array_keys($rows));
        $bcc = [];
        $missing = [];
        foreach ($ids as $id) {
            $mails = Contacts::emails([$rows[$id]['email']]);
            if ($mails === []) {
                $missing[] = $rows[$id]['name'] !== '' ? $rows[$id]['name'] : $rows[$id]['contact'];
            }
            $bcc = array_merge($bcc, $mails);
        }
        MailLink::open($this->gui, $this->cmd('show'), [], Contacts::emails($bcc), $missing, $this->plugin);
    }
}
