<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\Contacts;
use SchoolAdministration\School\FreeLetter;
use SchoolAdministration\School\Record;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Eltern" (user decision 2026-12-17): the parents of the active
 * students, taken from their records; e-mail to all or the chosen ones
 * (Bcc, ILIAS mail editor). Only shown if there are parents.
 */
final class ParentsTab extends ConfigTab
{
    use SingleView;

    private const NS = 'xsa_par';
    private const PARAM = 'xsa_par_sid';

    public function getId(): string
    {
        return 'parents';
    }

    public function execute(string $action): string
    {
        return match ($action) {
            'mail' => $this->mail(false),
            'mailAll' => $this->mail(true),
            'letter' => $this->letter(),
            'edit' => $this->editPage(),
            'save', 'saveNext' => $this->save($action),
            default => $this->show(),
        };
    }

    /** @return list<array{id: string, student: int, n: int, name: string, child: string, phone: string, email: string}> */
    private function rows(): array
    {
        return Contacts::parents((new ClassData($this->dic->database(), $this->gui->getSchoolObjId()))->students());
    }

    private function show(): string
    {
        $html = Intro::html($this->plugin, 'par_info');
        $rows = $this->rows();
        if ($rows === []) {
            return $html . $this->info($this->txt('par_none'));
        }
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('par_mail_all'), $this->link('mailAll')));
        $rows = [];
        foreach ($this->rows() as $r) {
            $this->ctrl->setParameter($this->gui, self::PARAM, $r['student']);
            $link = $this->link('edit');
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $rows[] = ['id' => $r['id'], 'name' => $r['name'], 'link' => $link, 'cells' => [
                'child' => ['value' => $r['child']],
                'phone' => ['value' => $r['phone']],
                'email' => ['value' => $r['email'] !== '' ? $r['email'] : $this->txt('mail_address_missing')],
            ]];
        }
        usort($rows, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        // the single view steps through the children in this order
        ListTable::rememberOrder('xsa_parents', array_map(static fn(array $r): string => $r['id'], $rows));
        Sheet::assets($this->plugin);
        return $html
            . '<form method="post" action="' . $this->e($this->formAction('mail')) . '">'
            . Sheet::table([
                'child' => $this->txt('par_col_child'),
                'phone' => $this->txt('par_col_phone'),
                'email' => $this->txt('par_col_email'),
            ], $rows, self::NS, $this->txt('par_col_name'))
            . '<div class="xsa-sheet-actions">' . $this->e($this->txt('grid_ticked')) . ' '
            . Sheet::button($this->cmd('mail'), $this->txt('mail_write'), true)
            // vocational school: the company replaces the parents
            . (LetterTab::forParents($this->dic->database(), $this->gui->getSchoolObjId()) ? ' ' . Sheet::button($this->cmd('letter'), $this->txt('ltr_write'), true) : '')
            . '</div>'
            . '</form>';
    }

    /** Id of the child of the request ("<student>-<n>" of the list or the single view), 0 if none. */
    private function requestedStudent(): int
    {
        $id = (string) (ListTable::getRequestedIds(self::NS)[0] ?? '');
        return $id !== '' ? (int) explode('-', $id)[0] : $this->queryInt(self::PARAM);
    }

    /** @return list<string> ids of the children with parents, in the order of the list */
    private function order(): array
    {
        $ids = array_values(array_unique(array_map(static fn(array $r): string => (string) $r['student'], $this->rows())));
        $last = array_values(array_unique(array_map(static fn(string $id): string => explode('-', $id)[0], ListTable::lastOrder('xsa_parents'))));
        return self::viewOrder($ids, $last);
    }

    /** @return list<string> */
    private static function items(): array
    {
        return array_merge(Record::parentFields(1), Record::parentFields(2));
    }

    private function parentForm(\SchoolAdministration\Modules\Absent\Data\Student $student, bool $hasNext): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $this->ctrl->setParameter($this->gui, self::PARAM, $student->id);
        $form->setFormAction($this->formAction('save'));
        $form->setTitle(sprintf($this->txt('par_edit_title'), Html::e(trim($student->firstName() . ' ' . $student->lastName()))));
        $form->setDescription($this->txt('par_edit_info'));
        foreach ([1, 2] as $n) {
            $this->addSection($form, $this->txt('par_parent_' . $n));
            $items = [];
            foreach (Record::PARENT as $field) {
                $items['p' . $n . '_' . $field] = $this->txt('abs_col_' . $field);
            }
            $this->addItems($form, $student, $items);
        }
        $this->addSaveButtons($form, $hasNext);
        return $form;
    }

    private function editPage(?\ilPropertyFormGUI $form = null): string
    {
        $this->keepGaps();
        $order = $this->order();
        $student = $this->editor()->student($this->requestedStudent());
        // also a child without parents yet ("Lücken finden" › "Öffnen")
        if ($student === null || $this->editor()->isArchived($student->id)) {
            $this->redirect('show');
        }
        $this->navigation($order, (string) $student->id, 'edit', self::PARAM);
        return ($form ?? $this->parentForm($student, self::nextId($order, (string) $student->id) !== null))->getHTML();
    }

    private function save(string $action): string
    {
        $this->keepGaps();
        $order = $this->order();
        $student = $this->editor()->student($this->requestedStudent());
        // also a child without parents yet ("Lücken finden" › "Öffnen")
        if ($student === null || $this->editor()->isArchived($student->id)) {
            $this->redirect('show');
        }
        $next = self::nextId($order, (string) $student->id);
        $form = $this->parentForm($student, $next !== null);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->editPage($form);
        }
        $this->savedMessage($this->editor()->save($student, self::readItems($form, self::items())));
        $this->afterSave($action, self::PARAM, (string) $student->id, $next);
    }

    /** "Brief schreiben" to the ticked parents. */
    private function letter(): never
    {
        LetterTab::open($this->gui, $this->plugin, FreeLetter::PARENT, MailLink::chosen(self::NS, array_column($this->rows(), 'id')), $this->cmd('show'));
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
                $missing[] = $rows[$id]['name'];
            }
            $bcc = array_merge($bcc, $mails);
        }
        MailLink::open($this->gui, $this->cmd('show'), [], Contacts::emails($bcc), $missing, $this->plugin);
    }
}
