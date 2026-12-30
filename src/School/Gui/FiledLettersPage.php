<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Modules\Absent\Config\AbsentSettings;
use SchoolAdministration\School\FiledLetters;
use SchoolAdministration\UI\Html;

/**
 * "Abgelegte Briefe" of one student (or the trainees of one company):
 * upload the finished letter, open and delete the filed ones. Opened from
 * every page of a letter, before and after sending; LetterTab answers the
 * commands ("letter_filed…") and says which students the page may show.
 */
final class FiledLettersPage extends ConfigTab
{
    /** Command of the page to go back to. */
    private const P_BACK = 'xsa_fback';
    private const P_FILE = 'xsa_file';
    /** Page to go back to => its own parameter, kept in every link here. */
    private const BACK = [
        'letter_show' => null, 'absWrite' => null, 'absLetter' => 'xsa_letter', 'prLetter' => null,
        'classes_edit' => 'xsa_stu_id', 'classes_archived' => null,
    ];

    /** @var array<int, string> student of the class list => name */
    private array $students = [];
    private string $default = '';

    /** @param array<int, string> $students */
    public static function of(object $gui, \ilSchoolAdministrationPlugin $plugin, array $students, string $defaultBack): self
    {
        $page = new self($gui, $plugin);
        $page->students = $students;
        $page->default = $defaultBack;
        return $page;
    }

    public function getId(): string
    {
        return 'letter';
    }

    /** Link to this page; the parameters of the present page must be set. */
    public static function linkTo(object $gui, string $back): string
    {
        global $DIC;
        $DIC->ctrl()->setParameter($gui, self::P_BACK, $back);
        $link = $DIC->ctrl()->getLinkTarget($gui, 'letter_filed');
        $DIC->ctrl()->setParameter($gui, self::P_BACK, null);
        return $link;
    }

    /** "Fertigen Brief ablegen", or "Abgelegte Briefe (2)" once there are some and the page does not list them itself. */
    public function button(string $back, bool $listed = false): \ILIAS\UI\Component\Button\Standard
    {
        $count = $listed ? 0 : count($this->letters()->of(array_keys($this->students)));
        return $this->ui->button()->standard(
            $count > 0 ? sprintf($this->txt('ltr_filed_count'), $count) : $this->txt('ltr_filed_add'),
            self::linkTo($this->gui, $back)
        );
    }

    /** Rows with a download link each, for the page of a student. @return list<string> */
    public function rows(): array
    {
        $icon = $this->render($this->ui->symbol()->icon()->standard('file', '', 'medium'));
        $rows = [];
        foreach ($this->letters()->of(array_keys($this->students)) as $letter) {
            $rows[] = OverviewRows::todo($icon, $letter['title'], sprintf($this->txt('ltr_filed_of'), self::day($letter['date'])), '', false, $this->fileLink('filedGet', $letter['id']));
        }
        return $rows;
    }

    public function execute(string $action): string
    {
        $back = $this->back();
        $this->ctrl->setParameter($this->gui, self::P_BACK, $back);
        if ((self::BACK[$back] ?? null) !== null) {
            $this->ctrl->saveParameter($this->gui, self::BACK[$back]);
        }
        if ($this->students === []) {
            $this->ctrl->redirect($this->gui, $back);
        }
        return match ($action) {
            'filedSave' => $this->save(),
            'filedGet' => $this->get(),
            'filedAsk' => $this->ask(),
            'filedRemove' => $this->remove(),
            default => $this->page(),
        };
    }

    private function back(): string
    {
        $back = $this->queryString(self::P_BACK);
        return array_key_exists($back, self::BACK) ? $back : $this->default;
    }

    private function letters(): FiledLetters
    {
        return new FiledLetters($this->dic->database(), $this->dic->resourceStorage(), $this->gui->getSchoolObjId());
    }

    private static function day(string $date): string
    {
        return implode('.', array_reverse(explode('-', $date)));
    }

    private function fileLink(string $action, int $id): string
    {
        $this->ctrl->setParameter($this->gui, self::P_FILE, $id);
        $link = $this->link($action);
        $this->ctrl->setParameter($this->gui, self::P_FILE, null);
        return $link;
    }

    private function page(?\ilPropertyFormGUI $form = null): string
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->lng('back'), $this->ctrl->getLinkTarget($this->gui, $this->back())));
        $html = ($form ?? $this->uploadForm())->getHTML();
        $rows = '';
        $many = count($this->students) > 1;
        foreach ($this->letters()->of(array_keys($this->students)) as $letter) {
            $rows .= '<tr><td>' . $this->e(self::day($letter['date'])) . '</td>'
                . '<td><a href="' . $this->e($this->fileLink('filedGet', $letter['id'])) . '">' . $this->e($letter['title']) . '</a></td>'
                . ($many ? '<td>' . $this->e($this->students[$letter['student']]) . '</td>' : '')
                . '<td>' . $this->render($this->ui->button()->standard($this->lng('delete'), $this->fileLink('filedAsk', $letter['id']))) . '</td></tr>';
        }
        if ($rows === '') {
            return $html;
        }
        $settings = new AbsentSettings();
        $title = '<h3>' . $this->e($this->txt('ltr_filed')) . '</h3>';
        return $html . $title . '<div class="table-responsive"><table class="table" style="width:auto">'
            . '<thead><tr><th>' . $this->e($this->txt('ltr_filed_date')) . '</th><th>' . $this->e($this->txt('ltr_filed_file')) . '</th>'
            . ($many ? '<th>' . $this->e($this->txt('ltr_filed_student')) . '</th>' : '') . '<th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . ($settings->keepOn() ? '<p class="small">' . $this->e(sprintf($this->txt('ltr_filed_keep'), $settings->keepCaseDays())) . '</p>' : '');
    }

    private function uploadForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('filedSave'));
        $form->setMultipart(true);
        $form->setTitle($this->txt('ltr_filed_add'));
        $form->setDescription(count($this->students) === 1 ? sprintf($this->txt('ltr_filed_info'), $this->e((string) current($this->students))) : '');
        if (count($this->students) > 1) {
            $student = new \ilSelectInputGUI($this->txt('ltr_filed_student'), 'student');
            $student->setRequired(true);
            $student->setOptions(['' => $this->txt('ltr_filed_choose')] + Html::options($this->students));
            $form->addItem($student);
        }
        $file = new \ilFileInputGUI($this->txt('ltr_filed_file'), 'file');
        $file->setSuffixes(FiledLetters::SUFFIXES);
        $file->setRequired(true);
        $form->addItem($file);
        $date = new \ilDateTimeInputGUI($this->txt('ltr_filed_date'), 'date');
        $date->setRequired(true);
        $date->setDate(new \ilDate(date('Y-m-d'), IL_CAL_DATE));
        $form->addItem($date);
        $form->addCommandButton($this->cmd('filedSave'), $this->txt('ltr_filed_save'));
        return $form;
    }

    private function save(): string
    {
        $form = $this->uploadForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->page($form);
        }
        $student = count($this->students) === 1 ? (int) array_key_first($this->students) : (int) $form->getInput('student');
        $item = $form->getItemByPostVar('date');
        $date = $item instanceof \ilDateTimeInputGUI ? $item->getDate() : null;
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        foreach ($upload->getResults() as $result) {
            if (isset($this->students[$student]) && $result->isOK() && FiledLetters::allowed($result->getName(), $result->getSize())) {
                $this->letters()->add($student, $result, $date !== null && !$date->isNull() ? $date->get(IL_CAL_DATE) : date('Y-m-d'), (int) $this->dic->user()->getId());
                $this->success('ltr_filed_saved');
                $this->redirect('filed');
            }
        }
        $form->getItemByPostVar('file')->setAlert($this->txt('ltr_filed_invalid'));
        $form->setValuesByPost();
        return $this->page($form);
    }

    /** @return array{id: int, student: int, rid: string, title: string, date: string, created: int} only a file of these students */
    private function requested(): array
    {
        $id = $this->queryInt(self::P_FILE);
        foreach ($this->letters()->of(array_keys($this->students)) as $letter) {
            if ($letter['id'] === $id) {
                return $letter;
            }
        }
        $this->redirect('filed');
    }

    private function get(): string
    {
        $this->letters()->deliver($this->requested());
        $this->redirect('filed');
    }

    private function ask(): string
    {
        $letter = $this->requested();
        $this->ctrl->setParameter($this->gui, self::P_FILE, $letter['id']);
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('filedRemove'));
        $confirm->setHeaderText($this->txt('ltr_filed_ask'));
        $confirm->addItem('letter', (string) $letter['id'], $this->e($letter['title']));
        $confirm->setConfirm($this->lng('delete'), $this->cmd('filedRemove'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('filed'));
        return $confirm->getHTML();
    }

    private function remove(): string
    {
        $this->letters()->delete($this->requested());
        $this->success('ltr_filed_removed');
        $this->redirect('filed');
    }
}
