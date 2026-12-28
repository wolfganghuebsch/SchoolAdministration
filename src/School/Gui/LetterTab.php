<?php

declare(strict_types=1);

namespace SchoolAdministration\School\Gui;

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Config\Gui\ConfigTab;
use SchoolAdministration\Config\Gui\LetterheadUpload;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\LetterSheet;
use SchoolAdministration\Letters\TemplateCleaner;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Letters\WritingHints;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\Absent\Data\TextBlocks;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\Contacts;
use SchoolAdministration\School\FreeLetter;
use SchoolAdministration\School\FullTime;
use SchoolAdministration\School\Initials;
use SchoolAdministration\School\LetterEmail;
use SchoolAdministration\School\Letterhead;
use SchoolAdministration\School\TrainerSalutations;

/**
 * "Brief schreiben" of the tabs Betriebe and Eltern (user decision
 * 2026-12-27): the filled letter is shown at once, it is downloaded and
 * finished in Word ("es soll der ausgefüllte brief mit der adressse
 * erscheinen"); no form, no subject. The letterhead is the school's or the
 * teacher's own one. Stored is only a finished letter she files herself
 * (FiledLettersPage). In the vocational school only to
 * companies: the company replaces the parents there.
 */
final class LetterTab extends ConfigTab
{
    use LetterheadUpload;

    /** Kind of the request for one student of the list: only her filed letters. */
    public const STUDENT = 's';

    /** "<kind>-<id>.<id>…" of the recipients */
    private const PARAM = 'xsa_ltr';

    /** Module "Brief schreiben": exactly one student, and the page to go back to. */
    private int $studentId = 0;
    private bool $minor = true;
    private string $back = '';

    /** For one student, inside an entry: to the company, the parents of a minor, or the adult. */
    public static function forStudent(object $gui, \ilSchoolAdministrationPlugin $plugin, int $studentId, bool $minor, string $back): self
    {
        $tab = new self($gui, $plugin);
        $tab->studentId = $studentId;
        $tab->minor = $minor;
        $tab->back = $back;
        return $tab;
    }

    public function getId(): string
    {
        return 'letter';
    }

    public function execute(string $action): string
    {
        if ($this->studentId === 0) {
            [$kind, $ids] = $this->requested();
            // the recipients stay in every link and form of the pages
            $this->ctrl->setParameter($this->gui, self::PARAM, self::pack($kind, $ids));
        }
        if (str_starts_with($action, 'filed')) {
            return $this->filed()->execute($action);
        }
        if ($this->studentId === 0 && $this->requested()[0] === self::STUDENT) {
            $this->ctrl->redirect($this->gui, 'classes_show');
        }
        return match ($action) {
            'make' => $this->make(),
            'template' => $this->template(),
            'details' => $this->detailsPage(),
            'saveDetails' => $this->saveDetails(),
            'upload' => $this->uploadPage(),
            'saveUpload' => $this->saveUpload(),
            'confirmRemove' => $this->confirmRemove(),
            'remove' => $this->remove(),
            default => $this->show(),
        };
    }

    // ------------------------------------------------------------------
    // recipients

    /** @param list<string> $ids rows of the list */
    public static function open(object $gui, \ilSchoolAdministrationPlugin $plugin, string $kind, array $ids, string $back): never
    {
        global $DIC;
        if ($ids === []) {
            $DIC->ui()->mainTemplate()->setOnScreenMessage('failure', $plugin->txt('ltr_none_ticked'), true);
            $DIC->ctrl()->redirect($gui, $back);
        }
        $DIC->ctrl()->setParameter($gui, self::PARAM, self::pack($kind, $ids));
        $DIC->ctrl()->redirect($gui, 'letter_show');
        exit;
    }

    /** May parents get a free letter? Never in the vocational school. */
    public static function forParents(\ilDBInterface $db, int $objId): bool
    {
        return FullTime::isFullTime($db, $objId);
    }

    /** @param list<string> $ids */
    public static function pack(string $kind, array $ids): string
    {
        return $kind . '-' . implode('.', $ids);
    }

    /** @return array{0: string, 1: list<string>} */
    public static function unpack(string $value): array
    {
        if (preg_match('/^([cps])-([0-9a-z]+(?:-\d)?(?:\.[0-9a-z]+(?:-\d)?)*)$/D', $value, $m) !== 1) {
            return [FreeLetter::COMPANY, []];
        }
        return [$m[1], array_values(array_unique(explode('.', $m[2])))];
    }

    /** @return array{0: string, 1: list<string>} */
    private function requested(): array
    {
        return self::unpack($this->queryString(self::PARAM));
    }

    public function isForParents(): bool
    {
        return $this->requested()[0] === FreeLetter::PARENT;
    }

    /** The filed letters of one student in "Schüler*innen". */
    public static function filedLink(object $gui, int $studentId, string $back): string
    {
        global $DIC;
        $DIC->ctrl()->setParameter($gui, self::PARAM, self::pack(self::STUDENT, [(string) $studentId]));
        $link = FiledLettersPage::linkTo($gui, $back);
        $DIC->ctrl()->setParameter($gui, self::PARAM, null);
        return $link;
    }

    public function isForStudent(): bool
    {
        return $this->requested()[0] === self::STUDENT;
    }

    /** The students these recipients belong to, and their filed letters. */
    public function filed(): FiledLettersPage
    {
        [$kind, $ids] = $this->requested();
        $students = match (true) {
            $this->studentId > 0 => [$this->studentId],
            $kind === self::STUDENT => array_map(intval(...), $ids),
            default => array_merge([], ...array_column($this->recipients(), 'students')),
        };
        return FiledLettersPage::of(
            $this->gui,
            $this->plugin,
            (new ClassData($this->dic->database(), $this->gui->getSchoolObjId()))->names($students),
            $this->back !== '' ? $this->back : ($kind === self::STUDENT ? 'classes_show' : 'letter_show')
        );
    }

    private function backCommand(): string
    {
        return $this->back !== '' ? $this->back : ($this->isForParents() ? 'parents_show' : 'companies_show');
    }

    private function blocks(): \Closure
    {
        $blocks = new TextBlocks($this->dic->database(), $this->plugin);
        return static fn(string $key): string => $blocks->get($key);
    }

    /**
     * The recipients of the request that are still in the list.
     *
     * @return list<array{label: string, values: array<string, string>, adult: string, class: string, students: list<int>}>
     */
    private function recipients(): array
    {
        $text = $this->blocks();
        $students = [];
        foreach ((new ClassData($this->dic->database(), $this->gui->getSchoolObjId()))->students() as $s) {
            $students[$s->id] = $s;
        }
        if ($this->studentId > 0) {
            return isset($students[$this->studentId]) ? $this->recipientOf($students[$this->studentId], $text) : [];
        }
        [$kind, $ids] = $this->requested();
        $result = [];
        if ($kind === FreeLetter::PARENT) {
            if (!self::forParents($this->dic->database(), $this->gui->getSchoolObjId())) {
                return [];
            }
            foreach (Contacts::parents(array_values($students)) as $row) {
                if (!in_array($row['id'], $ids, true)) {
                    continue;
                }
                $result[] = $this->parentRecipient($row, $students[$row['student']], $text);
            }
            return $result;
        }
        foreach (Contacts::companies(array_values($students)) as $row) {
            if (in_array($row['id'], $ids, true)) {
                $result[] = $this->companyRecipient($row, array_map(static fn(int $id): Student => $students[$id], $row['students']), $text);
            }
        }
        return $result;
    }

    /**
     * @param array{name: string, contact: string} $row of Contacts::companies()
     * @param list<Student> $trainees
     * @return array{label: string, values: array<string, string>, adult: string, class: string, students: list<int>}
     */
    private function companyRecipient(array $row, array $trainees, \Closure $text): array
    {
        $explicit = (string) (array_values(array_filter(array_map(static fn(Student $s): string => $s->get('c_contact_salutation'), $trainees)))[0] ?? '');
        $trainer = (new TrainerSalutations($this->dic->database()))->name($row['name'], $row['contact'], $explicit);
        $classes = array_values(array_unique(array_map(static fn(Student $s): string => $s->get('class'), $trainees)));
        return [
            'label' => $row['name'] !== '' ? $row['name'] : $row['contact'],
            'values' => FreeLetter::company($trainees, $trainer, $text),
            'adult' => '',
            'class' => count($classes) === 1 ? $classes[0] : '',
            'students' => array_map(static fn(Student $s): int => $s->id, $trainees),
        ];
    }

    /**
     * The one recipient of a letter about this student, by the same rule as
     * the absence letters: vocational school the company, else parent 1 of a
     * minor (without one parent 2), else the student.
     *
     * @return list<array{label: string, values: array<string, string>, adult: string, class: string, students: list<int>}>
     */
    private function recipientOf(Student $s, \Closure $text): array
    {
        if (!self::forParents($this->dic->database(), $this->gui->getSchoolObjId())) {
            $row = Contacts::companies([$s])[0] ?? null;
            return $row === null ? [] : [$this->companyRecipient($row, [$s], $text)];
        }
        if (!$this->minor) {
            return [[
                'label' => trim($s->firstName() . ' ' . $s->lastName()),
                'values' => FreeLetter::adult($s, $text),
                'adult' => '',
                'class' => $s->get('class'),
                'students' => [$s->id],
            ]];
        }
        $row = Contacts::parents([$s])[0] ?? null;
        return $row === null ? [] : [$this->parentRecipient($row, $s, $text)];
    }

    /**
     * @param array{n: int, name: string} $row of Contacts::parents()
     * @return array{label: string, values: array<string, string>, adult: string, class: string, students: list<int>}
     */
    private function parentRecipient(array $row, Student $s, \Closure $text): array
    {
        return [
            'label' => trim(implode(' ', array_reverse(explode(', ', $row['name'], 2)))),
            'values' => FreeLetter::parent($s, $row['n'], $text),
            'adult' => $s->isMinorOn(new \DateTimeImmutable('today')) === false ? trim($s->firstName() . ' ' . $s->lastName()) : '',
            'class' => $s->get('class'),
            'students' => [$s->id],
        ];
    }

    // ------------------------------------------------------------------
    // the letter

    private function letterhead(): Letterhead
    {
        return new Letterhead($this->dic->database(), $this->dic->resourceStorage());
    }

    private function userId(): int
    {
        return (int) $this->dic->user()->getId();
    }

    private function show(): string
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            $this->ctrl->setParameter($this->gui, self::PARAM, null);
            $this->ctrl->redirect($this->gui, $this->backCommand());
        }
        $this->backButton($this->backCommand(), $this->back !== '' ? 'abs_write_back' : ($this->isForParents() ? 'ltr_back_parents' : 'ltr_back_companies'));
        $filed = $this->filed()->button('letter_show');
        if ($this->letterhead()->of($this->userId()) === null) {
            $this->dic->toolbar()->addComponent($filed);
            $admin = ConfigLink::to('letterdetails_show');
            $buttons = [];
            if ($admin !== null) {
                $buttons[] = $this->ui->button()->standard($this->txt('ltr_to_admin'), $admin);
            }
            $buttons[] = $this->ui->button()->standard($this->txt('ltr_own_upload'), $this->link('upload'));
            return $this->render($this->ui->messageBox()->info($this->txt($admin !== null ? 'ltr_no_template' : 'ltr_no_template_ask'))->withButtons($buttons));
        }
        $count = count($recipients);
        $this->dic->toolbar()->addText($this->render($this->ui->button()->primary($this->txt($count === 1 ? 'ltr_make' : 'ltr_make_many'), $this->link('make'))));
        $this->dic->toolbar()->addComponent($filed);
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/letter.css');
        $html = '<p>' . $this->e($count === 1 ? $this->txt('ltr_finish') : sprintf($this->txt('ltr_finish_many'), $count, $recipients[0]['label'])) . '</p>';
        $hints = $this->hints($recipients);
        if ($hints !== []) {
            $html .= '<p class="small">' . implode('<br>', array_map($this->e(...), $hints)) . '</p>';
        }
        $missing = $this->detailsForm(true);
        if ($missing !== null) {
            $html .= $missing->getHTML();
        }
        try {
            $sheet = LetterSheet::html($this->document([$recipients[0]]));
        } catch (\Throwable) {
            $sheet = '';
        }
        $html .= $sheet !== '' ? $sheet : $this->render($this->ui->messageBox()->info($this->txt('ltr_no_preview')));
        $accordion = new \ilAccordionGUI();
        $accordion->setId('xsa_ltr_head');
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->addItem($this->e($this->txt('ltr_adapt')), '<div style="padding:.75em 1em">' . $this->letterheadLine() . '</div>');
        return $html . $accordion->getHTML();
    }

    /**
     * What is worth knowing before sending; with several letters by name.
     *
     * @param list<array{label: string, values: array<string, string>, adult: string}> $recipients
     * @return list<string>
     */
    private function hints(array $recipients): array
    {
        $incomplete = [];
        $adult = [];
        foreach ($recipients as $r) {
            if ($r['values']['addressee_street'] === '' || $r['values']['addressee_city'] === '') {
                $incomplete[] = $r['label'];
            }
            if ($r['adult'] !== '') {
                $adult[] = $r['adult'];
            }
        }
        $hints = [];
        if ($incomplete !== []) {
            $hints[] = $this->txt('ltr_address_missing') . (count($recipients) > 1 ? ' (' . implode(', ', $incomplete) . ')' : '');
        }
        if ($adult !== []) {
            $hints[] = sprintf($this->txt('ltr_adult'), implode(', ', array_unique($adult)));
        }
        return $hints;
    }

    /** "Vorlage der Schule · Herunterladen · Eigene Vorlage hochladen" */
    private function letterheadLine(): string
    {
        $own = $this->letterhead()->own($this->userId()) !== null;
        $links = ['ltr_download' => 'template'] + ($own
            ? ['ltr_own_replace' => 'upload', 'ltr_own_remove' => 'confirmRemove']
            : ['ltr_own_upload' => 'upload']);
        $parts = [$this->e($this->txt($own ? 'ltr_uses_own' : 'ltr_uses_school'))];
        foreach ($links as $key => $action) {
            $parts[] = $this->anchor($key, $action);
        }
        $html = implode(' · ', $parts);
        $details = [];
        $fields = $this->fields();
        $initials = Initials::get($this->userId());
        $email = LetterEmail::get($this->userId());
        if ($initials !== '' && FreeLetter::prints($fields, 'reference')) {
            $details[] = $this->e($initials);
        }
        if ($email !== '' && FreeLetter::prints($fields, 'email')) {
            $details[] = $this->e($email);
        }
        if ($details !== []) {
            $html .= '<br>' . implode(' · ', $details) . ' · ' . $this->anchor('ltr_details_change', 'details');
        }
        return $html;
    }

    private function anchor(string $key, string $action): string
    {
        return '<a href="' . $this->e($this->link($action)) . '">' . $this->e($this->txt($key)) . '</a>';
    }

    /** @return list<array{name: string, instruction: string, hasResult: bool}> */
    private function fields(): array
    {
        $template = $this->letterhead()->of($this->userId());
        return $template === null ? [] : TemplateFieldScanner::scan($template['bytes']);
    }

    /** Initials and e-mail of the writer, stored once per person; $missing: only what is not known yet. */
    private function addDetails(\ilPropertyFormGUI $form, bool $missing): void
    {
        $fields = $this->fields();
        $initials = Initials::get($this->userId());
        if (FreeLetter::prints($fields, 'reference') && (!$missing || $initials === '')) {
            $input = new \ilTextInputGUI($this->txt('ltr_initials'), 'initials');
            $input->setMaxLength(Initials::MAX);
            $input->setInfo($this->txt('ltr_remembered'));
            $input->setValue($initials);
            $form->addItem($input);
        }
        $email = LetterEmail::get($this->userId());
        if (FreeLetter::prints($fields, 'email') && (!$missing || $email === '')) {
            $input = new \ilEMailInputGUI($this->txt('ltr_email'), 'email');
            $input->setInfo($this->txt($missing ? 'ltr_remembered' : 'ltr_email_info'));
            $input->setValue($missing ? '' : LetterEmail::stored($this->userId()));
            $form->addItem($input);
        }
    }

    private function storeDetails(\ilPropertyFormGUI $form): void
    {
        if ($form->getItemByPostVar('initials') !== null) {
            Initials::set($this->userId(), (string) $form->getInput('initials'));
        }
        if ($form->getItemByPostVar('email') !== null) {
            LetterEmail::set($this->userId(), trim((string) $form->getInput('email')));
        }
    }

    /** @param list<array{label: string, values: array<string, string>, class: string}> $recipients */
    private function document(array $recipients): string
    {
        $template = $this->letterhead()->of($this->userId());
        $day = new \DateTimeImmutable('today');
        $fields = $this->fields();
        $user = $this->dic->user();
        $group = \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId());
        $letters = [];
        foreach ($recipients as $r) {
            $values = $r['values'] + [
                'class' => $r['class'] !== '' ? $r['class'] : $group,
                'class_teacher' => trim($user->getFirstname() . ' ' . $user->getLastname()),
                'reference' => Initials::get($this->userId()),
            ];
            $letters[] = new Letter(FreeLetter::fill($fields, $values, LetterEmail::get($this->userId()), $day), [], $r['label'], true);
        }
        $text = $this->blocks();
        return WritingHints::insert((new TemplateMerger($template['bytes'], $template['name']))->merge($letters), $text('hint_subject'), $text('hint_body'));
    }

    private function make(): string
    {
        $recipients = $this->recipients();
        if ($recipients === [] || $this->letterhead()->of($this->userId()) === null) {
            $this->redirect('show');
        }
        $name = LetterFile::name(
            $this->txt(count($recipients) === 1 ? 'ltr_file_one' : 'ltr_file_many'),
            LetterFile::className(array_column($recipients, 'class'), \ilObjSchoolAdministration::lookupClassTitle($this->gui->getSchoolObjId())),
            count($recipients) === 1 ? $recipients[0]['label'] : $this->txt($this->isForParents() ? 'ltr_file_parents' : 'ltr_file_companies'),
            date('d.m.Y')
        );
        LetterFile::send($this->dic, $this->document($recipients), $name . '.docx', LetterFile::DOCX);
    }

    // ------------------------------------------------------------------
    // letterhead and details of the teacher

    private function backButton(string $command, string $key): void
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt($key), $this->ctrl->getLinkTarget($this->gui, $command)));
    }

    /** Only a cleaned copy leaves the plugin (no old mail merge values, no author names). */
    private function template(): string
    {
        $template = $this->letterhead()->of($this->userId());
        if ($template === null) {
            $this->redirect('show');
        }
        LetterFile::send($this->dic, TemplateCleaner::clean($template['bytes']), $template['name'], LetterFile::DOCX);
    }

    /** @param bool $missing only what is not known yet, null if nothing is missing */
    private function detailsForm(bool $missing = false): ?\ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setFormAction($this->formAction('saveDetails'));
        $form->setTitle($this->txt('ltr_details'));
        $this->addDetails($form, $missing);
        if ($missing && $form->getItems() === []) {
            return null;
        }
        $form->addCommandButton($this->cmd('saveDetails'), $this->lng('save'));
        if (!$missing) {
            $form->addCommandButton($this->cmd('show'), $this->lng('cancel'));
        }
        return $form;
    }

    private function detailsPage(): string
    {
        return $this->detailsForm()->getHTML();
    }

    private function saveDetails(): string
    {
        $form = $this->detailsForm();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->storeDetails($form);
        $this->success('cfg_saved');
        $this->redirect('show');
    }

    private function uploadPage(): string
    {
        return $this->letterheadForm('ltr_own_upload', 'ltr_own_info')->getHTML();
    }

    private function saveUpload(): string
    {
        $form = $this->letterheadForm('ltr_own_upload', 'ltr_own_info');
        $rid = $this->storeLetterhead($form);
        if ($rid === null) {
            return $form->getHTML();
        }
        $this->letterhead()->setOwn($this->userId(), $rid);
        $this->success('ltr_own_saved');
        $this->redirect('show');
    }

    private function confirmRemove(): string
    {
        $own = $this->letterhead()->own($this->userId());
        if ($own === null) {
            $this->redirect('show');
        }
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->formAction('remove'));
        $confirm->setHeaderText($this->txt('ltr_own_remove_confirm'));
        $confirm->addItem('own', '1', $this->e($own['name']));
        $confirm->setConfirm($this->txt('ltr_own_remove'), $this->cmd('remove'));
        $confirm->setCancel($this->lng('cancel'), $this->cmd('show'));
        return $confirm->getHTML();
    }

    private function remove(): string
    {
        $this->letterhead()->removeOwn($this->userId());
        $this->success('ltr_own_removed');
        $this->redirect('show');
    }
}
