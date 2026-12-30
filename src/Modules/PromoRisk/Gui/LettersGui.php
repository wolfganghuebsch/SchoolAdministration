<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk\Gui;

use SchoolAdministration\Config\ConfigLink;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Letters\EmptyHint;
use SchoolAdministration\Letters\Letter;
use SchoolAdministration\Letters\LetterFile;
use SchoolAdministration\Letters\LetterPreview;
use SchoolAdministration\Letters\TemplateFieldScanner;
use SchoolAdministration\Letters\TemplateMerger;
use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\PromoRisk\Data\ConferenceStudents;
use SchoolAdministration\Modules\PromoRisk\Data\PrEntry;
use SchoolAdministration\Modules\PromoRisk\Data\PrField;
use SchoolAdministration\Modules\PromoRisk\Data\PrLetterValues;
use SchoolAdministration\Modules\PromoRisk\Data\PrTemplateRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrTexts;
use SchoolAdministration\Modules\PromoRisk\Data\RiskCalc;
use SchoolAdministration\Modules\PromoRisk\Data\SentRepository;
use SchoolAdministration\Modules\PromoRisk\Data\TrackTexts;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;
use SchoolAdministration\School\ClassData;
use SchoolAdministration\School\Gui\LetterTab;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\UI\Html;
use SchoolAdministration\UI\ListTable;

/**
 * Tab "Briefe": one letter per student with a risk level, filled from the
 * Word template of the class's education programme (minor or adult by the
 * age on the letter date). Preview, recipient/salutation, "Angaben im Brief
 * ändern" (corrections stay with the student of this conference), download
 * of one letter or of all letters of a group as one Word file. A class
 * teacher always signs (user decision 2026-12-16): the person who makes
 * the letters if she is one, else the class teacher of the Kollegium
 * (chosen if there are several); name and initials («Name_L», «Kuerzel»)
 * are hers.
 */
final class LettersGui extends PrPage
{
    public const COMMANDS = [
        'prLetters', 'prLetter', 'prLetterSave', 'prLetterReset', 'prLetterDownload', 'prLettersDownload',
        'prInitials', 'prInitialsSave', 'prLettersTrackSave', 'prAdultsSave',
        'prSentConfirm', 'prSentDo', 'prSentDownload', 'prReturned', 'prReturnedSave',
        // the finished letters of the student (LetterTab, FiledLettersPage)
        'letter_filed', 'letter_filedSave', 'letter_filedGet', 'letter_filedAsk', 'letter_filedRemove',
    ];

    public const P_STUDENT = 'pr_student';
    private const P_GROUP = 'pr_grp';
    private const P_SENT = 'pr_sent';
    private const NS = 'xsa_prletter';
    private const POST_ADULT = 'pr_adult';
    private const PREF_INITIALS = \SchoolAdministration\School\Initials::PREF;
    /** Keys in the correction of a student that are no merge fields. */
    private const SALUTATION = '@salutation';

    public function execute(string $command): string
    {
        if (str_starts_with($command, 'letter_')) {
            $tab = $this->letterTab($this->requestedStudent()['student']);
            return $tab !== null ? $tab->execute(substr($command, strlen('letter_'))) : $this->overview();
        }
        return match ($command) {
            'prLetter' => $this->signerId() > 0 ? $this->letter() : $this->overview(),
            'prLetterSave' => $this->saveLetter(),
            'prLetterReset' => $this->resetLetter(),
            'prLetterDownload' => $this->signerId() > 0 ? $this->downloadOne() : $this->overview(),
            'prLettersDownload' => $this->signerId() > 0 ? $this->downloadGroup() : $this->overview(),
            'prInitials' => $this->initialsForm()->getHTML(),
            'prAdultsSave' => $this->saveAdults(),
            'prLettersTrackSave' => $this->saveTrack('prLetters'),
            'prInitialsSave' => $this->saveInitials(),
            'prSentConfirm' => $this->signerId() > 0 ? $this->confirmSent() : $this->overview(),
            'prSentDo' => $this->signerId() > 0 ? $this->markSent() : $this->overview(),
            'prSentDownload' => $this->downloadSent(),
            'prReturned' => $this->returnedToday(),
            'prReturnedSave' => $this->saveReturned(),
            default => $this->overview(),
        };
    }

    // ---------------------------------------------------------------------
    // data of the letters
    // ---------------------------------------------------------------------

    /**
     * The class teacher who signs: the current user if she is one, else the
     * chosen one, else the only one; 0 if none (or several and none chosen).
     */
    private function signerId(): int
    {
        $teachers = \SchoolAdministration\School\Staff::classTeachers($this->objId());
        $chosen = $this->entry()->signerId;
        return match (true) {
            in_array($this->userId, $teachers, true) => $this->userId,
            in_array($chosen, $teachers, true) => $chosen,
            count($teachers) === 1 => $teachers[0],
            default => 0,
        };
    }

    private function initials(): string
    {
        $id = $this->signerId();
        return $id > 0 ? trim((string) \ilObjUser::_lookupPref($id, self::PREF_INITIALS)) : '';
    }

    private function teacherName(): string
    {
        $id = $this->signerId();
        if ($id <= 0) {
            return '';
        }
        $name = \ilObjUser::_lookupName($id);
        return trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? ''));
    }

    /** @return array{0: string, 1: string}|null file name and bytes of the group's template */
    private function template(string $group): ?array
    {
        $db = $this->dic->database();
        $template = (new LetterTemplateRepository($db, PromoRiskModule::ID))->get((new PrTemplateRepository($db))->templateId($this->trackId(), $group));
        $files = new ResourceFiles($this->dic->resourceStorage());
        if ($template === null || !$files->exists((string) $template['rid'])) {
            return null;
        }
        return [(string) $template['file_name'], $files->getContent((string) $template['rid'])];
    }

    /**
     * One box for all missing Word templates: the administration gets the
     * button to the place, everybody else reads whom to ask.
     *
     * @param list<string> $groups
     */
    private function templateMissing(array $groups): string
    {
        if ($groups === []) {
            return '';
        }
        $link = ConfigLink::to('prtracks_show');
        $key = 'pr_letters_no_template_' . (count($groups) > 1 ? 'both' : $groups[0]);
        $box = $this->ui->messageBox()->info($this->txt($key) . ($link === null ? ' ' . $this->txt('pr_letters_no_template_ask') : ''));
        if ($link !== null) {
            $box = $box->withButtons([$this->ui->button()->standard($this->txt('pr_letters_no_template_button'), $link)]);
        }
        return $this->render($box);
    }

    /**
     * The students of the conference with their row of the class master data.
     *
     * @return array<int, array{pr: array, student: Student}> by student id (only active ones)
     */
    private function students(): array
    {
        return ConferenceStudents::load($this->dic->database(), $this->objId(), $this->entryId);
    }

    private function letterDay(PrEntry $entry): \DateTimeImmutable
    {
        return new \DateTimeImmutable($entry->letterDate !== '' ? $entry->letterDate : 'today');
    }

    /**
     * @return list<array{name: string, value: string, computed: string, assignment: PrField, corrected: bool}>
     */
    private function rows(PrEntry $entry, array $item, string $group, array $fields, array $codes): array
    {
        $db = $this->dic->database();
        $texts = (new TrackTexts($db))->forTrack($this->trackId());
        $blocks = new PrTexts($db, $this->plugin);
        $corrections = $item['pr']['correction'];
        $salutation = (string) ($corrections[self::SALUTATION] ?? '');
        unset($corrections[self::SALUTATION]);
        return PrLetterValues::compute(
            $fields,
            (new PrTemplateRepository($db))->fields($this->trackId(), $group) + PrField::suggest($fields, $this->levels()),
            $item['student'],
            $group,
            $salutation,
            [
                // the student's class from the uploaded list, else the group
                'class' => LetterFile::className([(string) $item['student']->get('class')], $this->classTitle()),
                'teacher' => $this->teacherName(),
                'initials' => $this->initials(),
                'letter' => $this->letterDay($entry),
                'conference' => $entry->conferenceDate !== null ? new \DateTimeImmutable($entry->conferenceDate) : null,
                'track' => $texts['track_name'],
                'combination' => $texts['combination'],
                'subjects' => $entry->subjects,
                'codes' => $codes,
                'levels' => $this->levels(),
            ],
            static fn(string $key): string => $blocks->get($key),
            $corrections,
            $this->following($group)
        );
    }

    /** @var array<string, array<string, string>> group => field => next field, per request */
    private array $following = [];

    /** @return array<string, string> the field right behind each field of the group's template */
    private function following(string $group): array
    {
        if (!isset($this->following[$group])) {
            $template = $this->template($group);
            $this->following[$group] = $template !== null ? \SchoolAdministration\Letters\Salutation::followingFields($template[1]) : [];
        }
        return $this->following[$group];
    }

    /** @param list<array{name: string, value: string}> $rows */
    private static function letterOf(array $rows, string $label = ''): Letter
    {
        $values = [];
        foreach ($rows as $row) {
            // an empty cross keeps its line, only missing values may drop one
            $cross = in_array(($row['assignment'] ?? null)?->kind, [PrField::CROSS, PrField::SUBJECT_CROSS], true);
            $values[$row['name']] = $cross && $row['value'] === '' ? "\u{00A0}" : $row['value'];
        }
        return new Letter($values, [], $label, true);
    }

    // ---------------------------------------------------------------------
    // overview
    // ---------------------------------------------------------------------

    private function overview(): string
    {
        $entry = $this->entry();
        if (!$entry->isSetUp()) {
            return $this->notReady($entry);
        }
        $levels = $this->levels();
        $missing = $this->trackMissing('prLettersTrackSave');
        if ($missing !== '') {
            return $missing;
        }
        $this->dic->ui()->mainTemplate()->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $html = $this->intro('pr_letters_info');
        if ($this->signerId() <= 0) {
            $several = count(\SchoolAdministration\School\Staff::classTeachers($this->objId())) > 1;
            $button = $several
                ? $this->ui->button()->standard($this->txt('pr_signer_choose'), $this->ctrl->getLinkTarget($this->gui, 'prInitials'))
                : $this->ui->button()->standard($this->txt('pr_to_staff'), ReturnTo::link($this->gui, 'teachers_show', 'prLetters'));
            return $html . $this->render($this->ui->messageBox()->info($this->txt($several ? 'pr_signer_missing' : 'pr_signer_none'))
                ->withButtons(\ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId()) || $several ? [$button] : []));
        }
        if ($this->initials() === '') {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('pr_initials_missing'))->withButtons([
                $this->ui->button()->standard($this->txt('pr_initials_set'), $this->ctrl->getLinkTarget($this->gui, 'prInitials')),
            ]));
        }
        $values = $this->repo->values($this->entryId);
        $day = $this->letterDay($entry);
        $records = [];
        $count = [PrLetterValues::MINOR => 0, PrLetterValues::ADULT => 0];
        $open = [];
        foreach ($this->students() as $id => $item) {
            $highest = RiskCalc::studentLevel($values[$id] ?? [], $entry->subjects, $levels);
            if ($highest === null) {
                continue;
            }
            $group = PrLetterValues::group($item['student'], $day);
            if ($group === null) {
                $open[$id] = $this->studentName($item['pr']);
            } else {
                $count[$group]++;
            }
            $records[] = [
                'id' => (string) $id,
                'data' => [
                    'name' => ListTable::text($this->studentName($item['pr'])),
                    'level' => ListTable::text($highest->name),
                    'to' => ListTable::text($this->txt($group === null ? 'pr_to_choose' : ($group === PrLetterValues::MINOR ? 'pr_to_parent' : 'pr_to_student'))),
                    'changed' => ListTable::text($item['pr']['correction'] !== [] ? $this->txt('pr_letter_changed') : ''),
                    'returned' => ListTable::text(self::date($item['pr']['returned'])),
                ],
                'sort' => ['name' => $this->studentName($item['pr'])],
            ];
        }
        $html .= '<p>' . $this->e(sprintf(
            $this->txt('pr_letters_facts'),
            self::date($entry->conferenceDate),
            self::date($entry->letterDate),
            $this->teacherName(),
            $this->initials() !== '' ? $this->initials() : '–'
        )) . ' <a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'prInitials')) . '">' . $this->e($this->txt('pr_initials_change')) . '</a></p>';
        if ($records === []) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('pr_letters_none')));
        }
        if ($open !== []) {
            $html .= $this->adultForm($open, array_filter($this->students(), static fn(array $i): bool => $i['student']->birthDate() !== null) === []);
        }
        $buttons = [];
        if (array_sum($count) === 0) {
            // always visible, so nobody has to look for it
            $buttons[] = [$this->ui->button()->standard($this->txt('pr_letters_download'), '')->withUnavailableAction()];
        }
        $missing = [];
        foreach ($count as $group => $n) {
            // with an open choice both groups are possible: a missing template shows at once
            if ($n === 0 && $open === []) {
                continue;
            }
            if ($this->template($group) === null) {
                $missing[] = $group;
                continue;
            }
            if ($n === 0) {
                continue;
            }
            $this->ctrl->setParameter($this->gui, self::P_GROUP, $group);
            // both groups look the same: the download as button, marking as sent quieter beside it
            $buttons[] = [
                $this->ui->button()->standard(
                    sprintf($this->txt('pr_letters_download_' . $group), $n),
                    $this->ctrl->getLinkTarget($this->gui, 'prLettersDownload')
                ),
                $this->ui->button()->shy(
                    sprintf($this->txt('pr_sent_mark_' . $group), $n),
                    $this->ctrl->getLinkTarget($this->gui, 'prSentConfirm')
                ),
            ];
            $this->ctrl->setParameter($this->gui, self::P_GROUP, null);
        }
        $html .= $this->templateMissing($missing);
        $gaps = $this->emptyHint($entry, $values, $levels, $day);
        if ($gaps !== '') {
            $html .= $this->render($this->ui->messageBox()->info($this->e(sprintf($this->txt('ltr_empty'), $gaps))));
        }
        // core toolbar: aligned buttons, like the other ILIAS pages
        foreach ($buttons as $i => $row) {
            if ($i > 0) {
                $this->dic->toolbar()->addSeparator();
            }
            foreach ($row as $button) {
                $this->dic->toolbar()->addComponent($button);
            }
        }
        $column = $this->ui->table()->column();
        return $html . (new ListTable('xsa_pr_letters', $this->txt('pr_letters'), [
            'name' => $column->text($this->txt('pr_student')),
            'level' => $column->text($this->txt('pr_highest')),
            'to' => $column->text($this->txt('pr_recipient')),
            'changed' => $column->text($this->txt('pr_letter_state')),
            'returned' => $column->text($this->txt('pr_returned')),
        ], $records))
            ->withRowAction('open', $this->txt('pr_letter_open'), $this->ctrl->getLinkTarget($this->gui, 'prLetter'), self::NS)
            ->withRowAction('returned', $this->txt('pr_returned_today'), $this->ctrl->getLinkTarget($this->gui, 'prReturned'), self::NS)
            ->render() . $this->sentList();
    }

    /**
     * Only for students without a readable date of birth: minor or adult,
     * all in one table with one "Speichern".
     *
     * @param array<int, string> $students id => name
     * @param bool               $none     nobody has a date of birth: the list was read without it
     */
    private function adultForm(array $students, bool $none): string
    {
        $box = $this->ui->messageBox()->info($none ? $this->txt('pr_letters_no_birth') : sprintf($this->txt('pr_letters_choose'), count($students)));
        if ($none && \ilSchoolAdministrationManageGUI::mayUse($this->gui->getRefId())) {
            $box = $box->withButtons([$this->ui->button()->standard($this->txt('stu_none_button'), ReturnTo::link($this->gui, 'classes_upload', 'prLetters'))]);
        }
        $rows = '';
        foreach ($students as $id => $name) {
            $cells = '';
            foreach (['0' => 'pr_adult_short_minor', '1' => 'pr_adult_short_adult'] as $value => $key) {
                $cells .= '<td><label class="radio-inline"><input type="radio" name="' . self::POST_ADULT . '[' . $id . ']" value="' . $value . '"> '
                    . $this->e($this->txt($key)) . '</label></td>';
            }
            $rows .= '<tr><th scope="row">' . $this->e($name) . '</th>' . $cells . '</tr>';
        }
        return '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'prAdultsSave')) . '">'
            . $this->render($box)
            . '<table class="table" style="width:auto">' . $rows . '</table>'
            . '<p><button type="submit" class="btn btn-default" name="cmd[prAdultsSave]">' . $this->e($this->dic->language()->txt('save')) . '</button></p>'
            . '</form>';
    }

    private function saveAdults(): never
    {
        $body = $this->isPost() ? $this->dic->http()->request()->getParsedBody() : null;
        $posted = is_array($body) && is_array($body[self::POST_ADULT] ?? null) ? $body[self::POST_ADULT] : [];
        $saved = false;
        foreach ($posted === [] ? [] : $this->students() as $id => $item) {
            $value = $posted[$id] ?? null;
            // a date of birth always decides
            if (in_array($value, ['0', '1'], true) && $item['student']->birthDate() === null) {
                $this->repo->setAdult($this->entryId, (int) $id, $value === '1');
                $saved = true;
            }
        }
        if ($saved) {
            $this->message('success', $this->txt('pr_letter_saved'), true);
        }
        $this->redirect('prLetters');
    }

    // ---------------------------------------------------------------------
    // one letter
    // ---------------------------------------------------------------------

    /** @return array{pr: array, student: Student} only a student of this conference */
    private function requestedStudent(): array
    {
        $id = ListTable::getRequestedId(self::NS);
        if ($id <= 0) {
            $query = $this->dic->http()->wrapper()->query();
            $id = $query->has(self::P_STUDENT) ? $query->retrieve(self::P_STUDENT, $this->dic->refinery()->kindlyTo()->int()) : 0;
        }
        $item = $this->students()[$id] ?? null;
        if ($item === null) {
            $this->redirect('prLetters');
        }
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $id);
        return $item;
    }

    private function recipientForm(array $item, ?string $group): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_recipient'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prLetterSave'));
        if ($item['student']->birthDate() === null) {
            $adult = new \ilSelectInputGUI($this->txt('pr_adult'), 'adult');
            $adult->setOptions(['' => $this->txt('pr_adult_choose'), '0' => $this->txt('pr_adult_minor'), '1' => $this->txt('pr_adult_adult')]);
            $adult->setInfo($this->txt('pr_adult_info'));
            $adult->setValue($item['pr']['adult'] === null ? '' : ($item['pr']['adult'] ? '1' : '0'));
            $form->addItem($adult);
        }
        $salutation = new \ilSelectInputGUI($this->txt('pr_salutation'), 'salutation');
        $options = [];
        foreach (PrLetterValues::SALUTATIONS as $s) {
            if ($s !== 'family' || $group !== PrLetterValues::ADULT) {
                $options[$s] = $this->txt('pr_sal_' . ($s !== '' ? $s : 'auto'));
            }
        }
        $salutation->setOptions($options);
        $salutation->setInfo($this->txt('pr_salutation_info'));
        $salutation->setValue((string) ($item['pr']['correction'][self::SALUTATION] ?? ''));
        $form->addItem($salutation);
        $form->addCommandButton('prLetterSave', $this->dic->language()->txt('save'));
        return $form;
    }

    private function letterTab(Student $student): ?LetterTab
    {
        $id = (new ClassData($this->dic->database(), $this->objId()))->idOf($student, true);
        return $id === 0 ? null : LetterTab::forStudent($this->gui, $this->gui->getPlugin(), $id, true, 'prLetter');
    }

    private function letter(): string
    {
        $entry = $this->entry();
        $item = $this->requestedStudent();
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt('pr_letters'), $this->ctrl->getLinkTarget($this->gui, 'prLetters')));
        $filed = $this->letterTab($item['student'])?->filed()->button('prLetter');
        if ($filed !== null) {
            $this->dic->toolbar()->addComponent($filed);
        }
        $group = PrLetterValues::group($item['student'], $this->letterDay($entry));
        $html = '<h3>' . $this->e($this->studentName($item['pr'])) . '</h3>' . $this->recipientForm($item, $group)->getHTML()
            . $this->returnedForm($item)->getHTML();
        if ($group === null) {
            return $html . $this->render($this->ui->messageBox()->info($this->txt('pr_letter_choose_first')));
        }
        $template = $this->template($group);
        if ($template === null) {
            return $html . $this->templateMissing([$group]);
        }
        $fields = TemplateFieldScanner::scan($template[1]);
        $rows = $this->rows($entry, $item, $group, $fields, $this->repo->values($this->entryId)[$item['pr']['id']] ?? []);
        $this->dic->toolbar()->addComponent($this->ui->button()->standard($this->txt('pr_letter_download'), $this->ctrl->getLinkTarget($this->gui, 'prLetterDownload')));
        try {
            $marked = [];
            foreach ($rows as $i => $row) {
                $marked[$i] = ['name' => $row['name'], 'value' => LetterPreview::mark($i, $row['value'])];
            }
            $preview = LetterPreview::html(
                (new TemplateMerger($template[1], $template[0]))->merge([self::letterOf($marked)]),
                static fn(int $i, string $value): string => '<mark title="' . htmlspecialchars($rows[$i]['name'] ?? '', ENT_QUOTES) . '">' . $value . '</mark>'
            );
            $html .= \SchoolAdministration\Modules\Absent\Procedure\FieldInfo::frame($preview);
        } catch (\Throwable) {
            $html .= $this->render($this->ui->messageBox()->info($this->txt('pr_preview_failed')));
        }
        $accordion = new \ilAccordionGUI();
        $accordion->setBehaviour(\ilAccordionGUI::ALL_CLOSED);
        $accordion->setId('xsa_pr_corr');
        $accordion->addItem($this->e($this->txt('pr_corrections')), $this->correctionsForm($rows)->getHTML());
        return $html . $accordion->getHTML();
    }

    /** @param list<array{name: string, value: string, computed: string}> $rows */
    private function correctionsForm(array $rows): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setDescription($this->txt('pr_corrections_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prLetterSave'));
        foreach ($rows as $i => $row) {
            $input = new \ilTextInputGUI(Html::e($row['name']), 'f' . $i);
            $input->setValue($row['value']);
            $input->setMaxLength(500);
            $input->setInfo(sprintf($this->txt('pr_corrections_computed'), $row['computed'] !== '' ? Html::e($row['computed']) : '–'));
            $form->addItem($input);
        }
        $form->addCommandButton('prLetterSave', $this->dic->language()->txt('save'));
        $form->addCommandButton('prLetterReset', $this->txt('pr_corrections_reset'));
        return $form;
    }

    private function saveLetter(): string
    {
        if (!$this->isPost()) {
            $this->redirect('prLetters');
        }
        $entry = $this->entry();
        $item = $this->requestedStudent();
        $id = $item['pr']['id'];
        $body = (array) $this->dic->http()->request()->getParsedBody();
        $correction = $item['pr']['correction'];
        if (array_key_exists('salutation', $body)) {
            // recipient form
            $s = (string) $body['salutation'];
            if (in_array($s, PrLetterValues::SALUTATIONS, true)) {
                $correction[self::SALUTATION] = $s;
                if ($s === '') {
                    unset($correction[self::SALUTATION]);
                }
            }
            if (array_key_exists('adult', $body) && $item['student']->birthDate() === null) {
                $adult = (string) $body['adult'];
                $this->repo->setAdult($this->entryId, $id, $adult === '' ? null : $adult === '1');
            }
        } else {
            // corrections: only values that differ from the computed one are kept
            $group = PrLetterValues::group($item['student'], $this->letterDay($entry));
            $template = $group !== null ? $this->template($group) : null;
            if ($template !== null) {
                $rows = $this->rows($entry, $item, $group, TemplateFieldScanner::scan($template[1]), $this->repo->values($this->entryId)[$id] ?? []);
                foreach ($rows as $i => $row) {
                    $value = $body['f' . $i] ?? null;
                    if (!is_string($value)) {
                        continue;
                    }
                    $value = mb_substr(trim($value), 0, 500);
                    if ($value === $row['computed']) {
                        unset($correction[$row['name']]);
                    } else {
                        $correction[$row['name']] = $value;
                    }
                }
            }
        }
        $this->repo->setCorrection($this->entryId, $id, $correction);
        $this->message('success', $this->txt('pr_letter_saved'), true);
        $this->redirect('prLetter');
    }

    /** Back to the computed values (the recipient choice stays). */
    private function resetLetter(): string
    {
        if (!$this->isPost()) {
            $this->redirect('prLetters');
        }
        $item = $this->requestedStudent();
        $keep = array_intersect_key($item['pr']['correction'], [self::SALUTATION => true]);
        $this->repo->setCorrection($this->entryId, $item['pr']['id'], $keep);
        $this->message('success', $this->txt('pr_corrections_reset_done'), true);
        $this->redirect('prLetter');
    }

    // ---------------------------------------------------------------------
    // downloads (filled copies; the template is never changed)
    // ---------------------------------------------------------------------

    private function downloadOne(): string
    {
        $entry = $this->entry();
        $item = $this->requestedStudent();
        $group = PrLetterValues::group($item['student'], $this->letterDay($entry));
        $template = $group !== null ? $this->template($group) : null;
        if ($template === null) {
            $this->redirect('prLetter');
        }
        $rows = $this->rows($entry, $item, $group, TemplateFieldScanner::scan($template[1]), $this->repo->values($this->entryId)[$item['pr']['id']] ?? []);
        $this->deliver((new TemplateMerger($template[1], $template[0]))->merge([self::letterOf($rows)]), $this->fileName($this->studentName($item['pr']), [$item['student']]));
    }

    private function requestedGroup(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $group = $query->has(self::P_GROUP) ? $query->retrieve(self::P_GROUP, $this->dic->refinery()->kindlyTo()->string()) : '';
        return in_array($group, PrTemplateRepository::GROUPS, true) ? $group : '';
    }

    /** All letters of one group (minor or adult) in one Word file, one letter per page. */
    private function downloadGroup(): string
    {
        $group = $this->requestedGroup();
        $file = $group !== '' ? $this->groupFile($group) : null;
        if ($file === null) {
            $this->redirect('prLetters');
        }
        $this->deliver($file[0], $this->fileName($this->txt('pr_file_' . $group), $file[2]));
    }

    /**
     * Values of the student list and the address that are missing, and in
     * whose letter; crosses and texts may be empty on purpose.
     *
     * @param array<int, array<string, string>> $values
     * @param list<RiskLevel> $levels
     */
    private function emptyHint(PrEntry $entry, array $values, array $levels, \DateTimeImmutable $day): string
    {
        $empty = [];
        $total = 0;
        $fields = [];
        foreach ($this->students() as $id => $item) {
            $group = PrLetterValues::group($item['student'], $day);
            if ($group === null || RiskCalc::studentLevel($values[$id] ?? [], $entry->subjects, $levels) === null) {
                continue;
            }
            $template = $this->template($group);
            if ($template === null) {
                continue;
            }
            $total++;
            $fields[$group] ??= TemplateFieldScanner::scan($template[1]);
            foreach ($this->rows($entry, $item, $group, $fields[$group], $values[$id] ?? []) as $row) {
                $a = $row['assignment'];
                $needed = $a->kind === PrField::COLUMN
                    || ($a->kind === PrField::SPECIAL && in_array($a->param, ['addressee_name', 'addressee_street', 'addressee_city'], true));
                if ($needed && trim($row['value']) === '') {
                    $empty[str_replace('_', ' ', $row['name'])][] = $this->studentName($item['pr']);
                }
            }
        }
        return EmptyHint::text($empty, $total, $this->txt(...));
    }

    /** @return array{0: string, 1: int, 2: list<Student>}|null bytes of the Word file, number of letters and their students, null if there are none */
    private function groupFile(string $group): ?array
    {
        $entry = $this->entry();
        $template = $this->template($group);
        if ($template === null) {
            return null;
        }
        $fields = TemplateFieldScanner::scan($template[1]);
        $values = $this->repo->values($this->entryId);
        $levels = $this->levels();
        $day = $this->letterDay($entry);
        $letters = [];
        $students = [];
        foreach ($this->students() as $id => $item) {
            if (RiskCalc::studentLevel($values[$id] ?? [], $entry->subjects, $levels) === null || PrLetterValues::group($item['student'], $day) !== $group) {
                continue;
            }
            $letters[] = self::letterOf($this->rows($entry, $item, $group, $fields, $values[$id] ?? []));
            $students[] = $item['student'];
        }
        return $letters === [] ? null : [(new TemplateMerger($template[1], $template[0]))->merge($letters), count($letters), $students];
    }

    // ---------------------------------------------------------------------
    // "Als verschickt markieren": the letters are kept as they went out
    // (locked); nothing else is locked (user decision 2026-12-16)
    // ---------------------------------------------------------------------

    private function confirmSent(): string
    {
        $group = $this->requestedGroup();
        if ($group === '') {
            $this->redirect('prLetters');
        }
        $this->ctrl->setParameter($this->gui, self::P_GROUP, $group);
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->ctrl->getFormAction($this->gui, 'prSentDo'));
        $confirm->setHeaderText(sprintf($this->txt('pr_sent_confirm'), $this->txt('pr_grp_' . $group)));
        $confirm->setConfirm($this->txt('pr_sent_do'), 'prSentDo');
        $confirm->setCancel($this->dic->language()->txt('cancel'), 'prLetters');
        return $confirm->getHTML();
    }

    private function markSent(): string
    {
        $group = $this->requestedGroup();
        $file = $this->isPost() && $group !== '' ? $this->groupFile($group) : null;
        if ($file === null) {
            $this->redirect('prLetters');
        }
        [$bytes, $count, $students] = $file;
        $name = $this->fileName($this->txt('pr_file_' . $group), $students);
        if (\SchoolAdministration\Letters\PdfConverter::isAvailable()) {
            try {
                $bytes = (new \SchoolAdministration\Letters\PdfConverter())->toPdf($bytes, 'docx');
                $name = substr($name, 0, -5) . '.pdf';
            } catch (\Throwable) {
                // keep the Word file
            }
        }
        (new SentRepository($this->dic->database(), $this->dic->resourceStorage()))->add($this->entryId, $group, $bytes, $name, $count, $this->userId);
        $entry = $this->entry();
        $entry->sentAt = time();
        $this->repo->save($entry);
        $this->message('success', sprintf($this->txt('pr_sent_done'), $count), true);
        $this->redirect('prLetters');
    }

    private function sentList(): string
    {
        $sent = (new SentRepository($this->dic->database(), $this->dic->resourceStorage()))->forEntry($this->entryId);
        if ($sent === []) {
            return '';
        }
        $items = '';
        foreach ($sent as $s) {
            $this->ctrl->setParameter($this->gui, self::P_SENT, $s['id']);
            $items .= '<li><a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'prSentDownload')) . '">' . $this->e($s['file_name']) . '</a> · '
                . $this->e(sprintf($this->txt('pr_sent_line'), date('d.m.Y H:i', $s['created']), $s['letters'], \ilObjUser::_lookupFullname($s['created_by'])))
                . '</li>';
        }
        $this->ctrl->setParameter($this->gui, self::P_SENT, null);
        return '<h3>' . $this->e($this->txt('pr_sent_title')) . '</h3><p>' . $this->e($this->txt('pr_sent_info')) . '</p><ul>' . $items . '</ul>';
    }

    private function downloadSent(): string
    {
        $query = $this->dic->http()->wrapper()->query();
        $id = $query->has(self::P_SENT) ? $query->retrieve(self::P_SENT, $this->dic->refinery()->kindlyTo()->int()) : 0;
        (new SentRepository($this->dic->database(), $this->dic->resourceStorage()))->deliver($this->entryId, $id);
        $this->redirect('prLetters');
    }

    // ---------------------------------------------------------------------
    // "Rückmeldung erhalten": ticking sets today, the date can be changed
    // ---------------------------------------------------------------------

    private function returnedToday(): string
    {
        $ids = ListTable::getRequestedIds(self::NS);
        $students = $this->students();
        foreach (array_map('intval', $ids) as $id) {
            if (isset($students[$id]) && $students[$id]['pr']['returned'] === '') {
                $this->repo->setReturned($this->entryId, $id, date('Y-m-d'));
            }
        }
        $this->message('success', $this->txt('pr_returned_saved'), true);
        $this->redirect('prLetters');
    }

    private function returnedForm(array $item): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_returned'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prReturnedSave'));
        $check = new \ilCheckboxInputGUI($this->txt('pr_returned_got'), 'returned');
        $check->setInfo($this->txt('pr_returned_info'));
        $check->setChecked($item['pr']['returned'] !== '');
        $date = new \ilDateTimeInputGUI($this->txt('pr_returned_on'), 'returned_on');
        if ($item['pr']['returned'] !== '') {
            $date->setDate(new \ilDate($item['pr']['returned'], IL_CAL_DATE));
        }
        $check->addSubItem($date);
        $form->addItem($check);
        $form->addCommandButton('prReturnedSave', $this->dic->language()->txt('save'));
        return $form;
    }

    private function saveReturned(): string
    {
        $item = $this->requestedStudent();
        $form = $this->returnedForm($item);
        if (!$this->isPost() || !$form->checkInput()) {
            $this->redirect('prLetter');
        }
        $date = '';
        if ((bool) $form->getInput('returned')) {
            $input = $form->getItemByPostVar('returned_on');
            $value = $input instanceof \ilDateTimeInputGUI ? $input->getDate() : null;
            $date = $value !== null && !$value->isNull() ? $value->get(IL_CAL_DATE) : date('Y-m-d');
        }
        $this->repo->setReturned($this->entryId, $item['pr']['id'], $date);
        $this->message('success', $this->txt('pr_returned_saved'), true);
        $this->redirect('prLetter');
    }

    /**
     * "Blauer Brief BFS1 minderjährig 10.01.2027.docx", for one letter with
     * the name of the student instead of the group.
     *
     * @param list<Student> $students
     */
    private function fileName(string $who, array $students): string
    {
        $class = LetterFile::className(array_map(static fn(Student $s): string => $s->get('class'), $students), $this->classTitle());
        return LetterFile::name($this->txt('pr_file_name'), $class, $who, $this->letterDay($this->entry())->format('d.m.Y')) . '.docx';
    }

    private function deliver(string $bytes, string $fileName): never
    {
        LetterFile::send($this->dic, $bytes, $fileName, LetterFile::DOCX);
    }

    // ---------------------------------------------------------------------
    // initials of the person who makes the letters
    // ---------------------------------------------------------------------

    /** "Unterschrift": who signs (only if the user is no class teacher and there are several) and the initials. */
    private function initialsForm(): \ilPropertyFormGUI
    {
        $this->dic->toolbar()->addComponent($this->ui->button()->standard('‹ ' . $this->txt('pr_letters'), $this->ctrl->getLinkTarget($this->gui, 'prLetters')));
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->txt('pr_signer'));
        $form->setDescription($this->txt('pr_signer_info'));
        $form->setFormAction($this->ctrl->getFormAction($this->gui, 'prInitialsSave'));
        $teachers = \SchoolAdministration\School\Staff::classTeachers($this->objId());
        if (!in_array($this->userId, $teachers, true) && count($teachers) > 1) {
            $options = [0 => $this->txt('pr_signer_select')];
            foreach ($teachers as $id) {
                $options[$id] = Html::e(\ilObjUser::_lookupFullname($id));
            }
            $select = new \ilSelectInputGUI($this->txt('pr_signer'), 'signer');
            $select->setOptions($options);
            $select->setRequired(true);
            $select->setValue((string) $this->signerId());
            $form->addItem($select);
        }
        $input = new \ilTextInputGUI($this->txt('pr_initials'), 'initials');
        $input->setMaxLength(10);
        $input->setSize(10);
        $input->setRequired(true);
        $input->setInfo($this->txt('pr_initials_info'));
        $input->setValue($this->initials());
        $form->addItem($input);
        $form->addCommandButton('prInitialsSave', $this->dic->language()->txt('save'));
        return $form;
    }

    private function saveInitials(): string
    {
        $form = $this->initialsForm();
        if (!$this->isPost() || !$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $teachers = \SchoolAdministration\School\Staff::classTeachers($this->objId());
        if ($form->getItemByPostVar('signer') !== null) {
            $chosen = (int) $form->getInput('signer');
            if (!in_array($chosen, $teachers, true)) {
                $form->setValuesByPost();
                $this->message('failure', $this->txt('pr_signer_missing'));
                return $form->getHTML();
            }
            $entry = $this->entry();
            $entry->signerId = $chosen;
            $this->repo->save($entry);
        }
        $signer = $this->signerId();
        $initials = mb_substr(trim((string) $form->getInput('initials')), 0, 10);
        if ($signer > 0 && $initials !== '') {
            // the initials belong to the signing class teacher, for all her letters
            \ilObjUser::_writePref($signer, self::PREF_INITIALS, $initials);
        }
        $this->message('success', $this->txt('pr_initials_saved'), true);
        $this->redirect('prLetters');
    }
}
