<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use SchoolAdministration\Modules\Absent\Data\Student;
use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookModule;
use SchoolAdministration\Modules\ClassBook\ClassBookRetention;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Absences;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\Changes;
use SchoolAdministration\Modules\ClassBook\Data\Patterns;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Plan;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;
use SchoolAdministration\Modules\ClassBook\Share\ClassShare;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;
use SchoolAdministration\Modules\ClassBook\Share\ShareRepository;
use SchoolAdministration\School\ClassSubjects;
use SchoolAdministration\School\Gui\MissingBox;
use SchoolAdministration\School\RecordEditor;
use SchoolAdministration\UI\Intro;
use SchoolAdministration\School\Gui\ClassListsTab;
use SchoolAdministration\School\Gui\ReturnTo;
use SchoolAdministration\School\StudentReport;

/**
 * The pages of a class book, like a classic one on paper (user message
 * 2026-12-27): "Eintragen" (one day, its blocks as buttons, per student the
 * mark and a remark, once per block subject and content), "Woche" (to read),
 * "Statistik" (whole days per student) and "Einrichten" (periods, weekdays,
 * select or tapping).
 */
final class BookGui
{
    private const P_DAY = 'cb_day';
    private const P_BLOCK = 'cb_block';
    private const P_VIEW = 'cb_view';
    private const P_PERIOD = 'cb_period';
    private const P_SORT = 'cb_sort';
    private const P_STUDENT = 'cb_student';
    private const F_EXCUSE = 'cb_excuse';
    private const F_ROWS = 'cb_rows';
    private const F_MARK = 'cb_mark';
    private const F_MINUTES = 'cb_minutes';
    private const F_IGNORE = 'cb_ignore';
    private const F_NOTE = 'cb_note';
    private const F_SUBJECT = 'cb_subject';
    private const F_CONTENT = 'cb_content';
    private const F_TASK = 'cb_task';
    private const F_DUE = 'cb_due';
    /** What is entered once per hour: key => field */
    private const LESSON = ['subject' => self::F_SUBJECT, 'content' => self::F_CONTENT, 'task' => self::F_TASK, 'due' => self::F_DUE];
    /** The state when the page was loaded: only what was changed on the page is saved (two teachers at once) */
    private const F_WAS = 'cb_was';

    private \ILIAS\DI\Container $dic;
    private \ilCtrlInterface $ctrl;
    private \ILIAS\UI\Factory $ui;
    private BookRepository $repo;
    private BookTexts $texts;
    private int $userId;
    private int $entryId;
    private ?RecordEditor $editor = null;
    /** This request changed subject, content or task */
    private bool $lessonChanged = false;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin,
        private readonly ClassBookModule $module
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ctrl = $DIC->ctrl();
        $this->ui = $DIC->ui()->factory();
        $this->repo = new BookRepository($DIC->database());
        $this->texts = new BookTexts($plugin);
        Marks::useSymbols((new ClassBookSettings())->symbols());
        $this->userId = (int) $DIC->user()->getId();
        $this->entryId = $gui->getEntry()->id;
    }

    public function execute(string $command): string
    {
        $tpl = $this->dic->ui()->mainTemplate();
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($this->plugin->getDirectory() . '/templates/css/class_book.css');
        $tpl->addJavaScript($this->plugin->getDirectory() . '/js/class_book.js');
        if (str_starts_with($command, BackupGui::COMMAND)) {
            return (new BackupGui($this->gui, $this->plugin))->execute($command);
        }
        if (str_starts_with($command, MaterialGui::COMMAND)) {
            return (new MaterialGui($this->gui, $this->plugin, $this->repo))->execute($command, $this->query(self::P_DAY), $this->query(self::P_BLOCK));
        }
        if (str_starts_with($command, TimetableGui::COMMAND)) {
            return (new TimetableGui($this->gui, $this->plugin, $this->repo))->execute($command);
        }
        return match ($command) {
            'cbSave' => $this->save(),
            'cbAuto' => $this->auto(),
            'cbGo' => $this->go(),
            'cbWeek' => $this->week(false),
            'cbWeekMarks' => $this->week(true),
            'cbExcuse', 'cbExcuseAll', 'cbExcuseLate' => $this->excuse($command),
            'cbExcuseAuto' => $this->excuseAuto(),
            'cbNewsOn' => $this->newsOn(),
            'cbHistory' => $this->history(),
            'cbStats' => $this->statistics(),
            'cbSetup' => $this->setup(),
            'cbSetupSave' => $this->saveSetup(),
            default => $this->show(),
        };
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function editor(): RecordEditor
    {
        return $this->editor ??= new RecordEditor($this->dic->database(), $this->gui->getEntry()->objId, $this->userId);
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    /** Also escapes braces: the ILIAS templates swallow {word}. */
    private function e(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    private function message(string $type, string $text): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, true);
    }

    private function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $command);
        exit;
    }

    private function query(string $name): string
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->kindlyTo()->string()) : '';
    }

    /** @return array<mixed> */
    private function body(): array
    {
        $body = $this->dic->http()->request()->getParsedBody();
        return is_array($body) ? $body : [];
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function mayLead(): bool
    {
        return $this->module->isLead($this->gui->getEntry(), $this->userId);
    }

    private static function name(?Student $s): string
    {
        return $s === null ? '?' : trim($s->lastName() . ', ' . $s->firstName(), ', ');
    }

    private function dayName(string $day): string
    {
        return $this->txt('cb_day_' . date('N', (int) strtotime($day)));
    }

    private static function date(string $day, string $format = 'd.m.Y'): string
    {
        return date($format, (int) strtotime($day));
    }

    /** A link to a page of the class book with a day (and a block). */
    private function link(string $command, ?string $day = null, ?string $block = null): string
    {
        $this->ctrl->setParameter($this->gui, self::P_DAY, $day);
        $this->ctrl->setParameter($this->gui, self::P_BLOCK, $block);
        $link = $this->ctrl->getLinkTarget($this->gui, $command);
        $this->ctrl->setParameter($this->gui, self::P_DAY, null);
        $this->ctrl->setParameter($this->gui, self::P_BLOCK, null);
        return $link;
    }

    /** The name leads to the days the student missed, for who may excuse them. */
    private function nameLink(Student $s): string
    {
        $name = $this->e(self::name($s));
        return $this->mayLead() ? '<a class="xsa-cb-name" href="' . $this->e($this->studentLink($s->id)) . '">' . $name . '</a>' : $name;
    }

    private function studentLink(?int $id): string
    {
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, $id);
        $link = $this->ctrl->getLinkTarget($this->gui, 'cbExcuse');
        $this->ctrl->setParameter($this->gui, self::P_STUDENT, null);
        return $link;
    }

    private function button(string $label, ?string $link, string $aria = ''): string
    {
        $aria = $aria !== '' ? ' aria-label="' . $this->e($aria) . '"' : '';
        return $link !== null
            ? '<a class="btn btn-default" href="' . $this->e($link) . '"' . $aria . '>' . $this->e($label) . '</a>'
            : '<span class="btn btn-default disabled" aria-disabled="true"' . $aria . '>' . $this->e($label) . '</span>';
    }

    /** The asked day if the class book has it, else the nearest one to today. */
    private function currentDay(Plan $plan): ?string
    {
        $day = $this->query(self::P_DAY);
        return Plan::isDate($day) && $plan->isDay($day) ? $day : $plan->nearest(date('Y-m-d'));
    }

    /** Students of a block: the active ones and archived ones with an entry there. @return list<Student> */
    private function studentsOf(array $marks): array
    {
        $students = $this->editor()->students();
        foreach ($this->editor()->archivedStudents() as $s) {
            if (isset($marks[$s->id])) {
                $students[] = $s;
            }
        }
        usort($students, static fn(Student $a, Student $b): int => strcoll(mb_strtolower(self::name($a)), mb_strtolower(self::name($b))));
        return $students;
    }

    /** No period yet, or none with a day: who sets it up gets the form, everybody else reads whom to ask. */
    private function withoutDays(Plan $plan): string
    {
        if ($this->mayLead()) {
            return ($plan->periods !== [] ? $this->render($this->ui->messageBox()->info($this->txt('cb_no_days'))) : '') . $this->setup();
        }
        return $this->render($this->ui->messageBox()->info($this->txt('cb_not_set_up')));
    }

    // ---------------------------------------------------------------------
    // Eintragen
    // ---------------------------------------------------------------------

    private function show(): string
    {
        if ($this->editor()->students() === []) {
            return MissingBox::students($this->gui, $this->plugin, 'cbShow');
        }
        $plan = $this->repo->plan($this->entryId);
        $day = $this->currentDay($plan);
        if ($day === null) {
            return $this->withoutDays($plan);
        }
        $allMarks = $this->repo->marks($this->entryId, $day, $day)[$day] ?? [];
        $lessons = $this->repo->lessons($this->entryId, $day, $day)[$day] ?? [];
        $used = array_map('strval', array_keys($allMarks + $lessons));
        $closed = $this->repo->closed($this->entryId, $day, $day)[$day] ?? [];
        $blocks = (new ClassBookSettings())->blocks();
        $ofDay = $blocks->forDay($used);
        $block = $this->query(self::P_BLOCK);
        if (!isset($ofDay[$block])) {
            $now = $day === date('Y-m-d') ? $blocks->at(date('H:i')) : null;
            $free = array_values(array_diff(array_map('strval', array_keys($ofDay)), array_map('strval', array_keys($closed))));
            $block = $now ?? $free[0] ?? (string) array_key_first($ofDay);
        }

        $buttons = '';
        foreach ($ofDay as $key => $times) {
            $key = (string) $key;
            $state = isset($closed[$key]) ? ['✓', 'cb_block_done'] : (in_array($key, $used, true) ? ['…', 'cb_block_open'] : ['', '']);
            $time = Blocks::times($times);
            $buttons .= '<a href="' . $this->e($this->link('cbShow', $day, $key)) . '" class="xsa-cb-block' . ($key === $block ? ' xsa-cb-active" aria-current="true' : '') . '">'
                . '<span>' . $this->e(Blocks::label($key)) . ($state[0] !== '' ? ' <span title="' . $this->e($this->txt($state[1])) . '" aria-label="' . $this->e($this->txt($state[1])) . '">' . $state[0] . '</span>' : '') . '</span>'
                . ($time !== '' ? '<small>' . $this->e($time) . '</small>' : '') . '</a>';
        }

        $marks = $allMarks[$block] ?? [];
        $lesson = $lessons[$block] ?? BookRepository::NO_LESSON;
        // Only for an hour nobody has begun; stored with the first entry, a subject taken out then stays out.
        $guess = $marks === [] && $lesson['subject'] . $lesson['content'] . $lesson['task'] . $lesson['due'] === '' && $lesson['ass'] === 0
            ? $this->repo->propose($this->entryId, $day, $block) : ['subject' => '', 'content' => '', 'planned' => false];
        $proposed = fn(string $key, string $info): array => $guess[$key] === '' ? ['', ''] : [' <small id="xsa_cb_guess_' . $key . '" title="' . $this->e($this->txt($info)) . '">' . $this->e($this->txt('cb_subject_guess')) . '</small>', ' aria-describedby="xsa_cb_guess_' . $key . '" data-guess'];
        $subjectHint = $proposed('subject', $guess['planned'] ? 'cb_tt_guess_info' : 'cb_subject_guess_info');
        $contentHint = $proposed('content', 'cb_tt_guess_info');
        $tap = $this->repo->settings($this->entryId)['mode'] === BookRepository::MODE_TAP;
        // the hour before: the last one of the day with marks, in short form left of the buttons
        $before = null;
        foreach (array_map('strval', array_keys($ofDay)) as $key) {
            if ($key === $block) {
                break;
            }
            $before = array_filter($allMarks[$key] ?? [], static fn(array $m): bool => $m['mark'] !== '') !== [] ? $key : $before;
        }
        $ignored = $this->repo->ignoredBefore($this->entryId, $day, $block);
        $rows = '';
        foreach ($this->studentsOf($marks) as $s) {
            $m = $marks[$s->id] ?? ['mark' => '', 'minutes' => 0, 'note' => ''];
            $rows .= $this->row($s, $m, $m['mark'] === '' && isset($ignored[$s->id]) ? Marks::IGNORED : $m['mark'], $tap, $before !== null ? $allMarks[$before][$s->id] ?? [] : null);
        }

        $this->ctrl->setParameter($this->gui, self::P_DAY, $day);
        $this->ctrl->setParameter($this->gui, self::P_BLOCK, $block);
        $action = $this->ctrl->getFormAction($this->gui, 'cbSave');
        $auto = $this->ctrl->getFormAction($this->gui, 'cbAuto');
        $remove = $this->ctrl->getFormAction($this->gui, MaterialGui::REMOVE);
        $this->ctrl->setParameter($this->gui, self::P_BLOCK, null);
        $this->ctrl->setParameter($this->gui, self::P_DAY, null);

        $previous = $plan->previous($day);
        $next = $plan->next($day);
        $html = Intro::html($this->plugin, $tap ? 'cb_tap_info' : 'cb_show_info')
            . $this->head('cbShow', $plan, $day, $this->dayName($day) . ', ' . self::date($day), [$previous, $next], ['cb_previous_day', 'cb_next_day'],
                $day !== date('Y-m-d') && $plan->isDay(date('Y-m-d')))
            . '<nav class="xsa-cb-blocks" aria-label="' . $this->e($this->txt('cb_blocks')) . '">' . $buttons . '</nav>';

        $span = $before !== null ? 3 : 2;
        $subjects = '';
        foreach ((new ClassSubjects($this->dic->database(), $this->gui->getEntry()->objId))->all() as $subject) {
            if (mb_strlen($subject) <= BookRepository::SUBJECT_LENGTH) {
                $subjects .= '<option value="' . $this->e($subject) . '"></option>';
            }
        }
        $files = new Material($this->plugin);
        $material = '';
        foreach ($lesson['material'] as $m) {
            $name = $files->title($m);
            $material .= '<li>' . $files->link($m) . '<button type="submit" form="xsa_cb_material" name="' . MaterialGui::F_REMOVE . '" value="' . $m['id'] . '" title="' . $this->e($this->txt('cb_material_remove')) . '" aria-label="'
                . $this->e($this->txt('cb_material_remove') . ': ' . $name) . '">×</button></li>';
        }
        $material = ($material !== '' ? '<ul>' . $material . '</ul>' : '') . '<a class="btn btn-default" href="' . $this->e($this->link(MaterialGui::COMMAND, $day, $block)) . '">' . $this->e($this->txt('cb_material_add')) . '</a>';
        $task = $this->task($lesson, $day, $block, $span);
        $messages = '';
        foreach (['saving' => 'cb_saving', 'saved' => 'cb_saved_at', 'failed' => 'cb_not_saved', 'gone' => 'cb_day_gone', 'out' => 'cb_logged_out', 'done' => 'cb_block_done', 'open' => 'cb_block_open'] as $name => $key) {
            $messages .= ' data-' . $name . '="' . $this->e($this->txt($key)) . '"';
        }
        return $html . '<form method="post" action="' . $this->e($action) . '" class="xsa-cb-form" data-auto="' . $this->e($auto) . '"' . $messages . ($tap ? ' data-tap' : '') . (isset($closed[$block]) ? ' data-closed' : '') . '>'
            . '<div class="xsa-cb-bar">' . $this->legend($tap ? [Marks::IGNORED] : Marks::ALL)
            . '<button type="button" class="btn btn-default xsa-cb-all">' . $this->e($this->txt('cb_all_present')) . '</button></div>'
            . '<table class="xsa-cb-table"><thead><tr><th>' . $this->e($this->txt('sbm_col_student')) . '</th>'
            . ($before !== null ? '<th class="xsa-cb-before"><abbr title="' . $this->e($this->txt('cb_before')) . '">' . $this->e(Blocks::label($before)) . '</abbr></th>' : '')
            . '<th class="xsa-cb-cell">' . ($tap ? $this->e($this->txt('cb_col_mark'))
                : '<span class="xsa-cb-now">' . $this->e($this->txt('cb_col_mark')) . '</span><span class="xsa-cb-later">' . $this->e($this->txt('cb_col_excuse')) . '</span>')
            . '</th><th class="xsa-cb-remark">' . $this->e($this->txt('cb_col_note')) . '</th></tr></thead><tbody>' . $rows . '</tbody>'
            // Subject and content end the sheet in its own columns, like in a class book.
            . '<tfoot><tr><th><label for="xsa_cb_subject">' . $this->e($this->txt('cb_subject')) . '</label>' . $subjectHint[0] . '</th><th colspan="' . $span . '"><label for="xsa_cb_content">'
            . $this->e($this->txt('cb_content')) . '</label>' . $contentHint[0] . '</th></tr><tr class="xsa-cb-lesson"><td>'
            . '<input type="text" id="xsa_cb_subject" class="form-control" name="' . self::F_SUBJECT . '" maxlength="' . BookRepository::SUBJECT_LENGTH . '" autocomplete="off" list="xsa_cb_subjects"' . $subjectHint[1] . ' value="' . $this->e($guess['subject'] !== '' ? $guess['subject'] : $lesson['subject']) . '">'
            . '<input type="hidden" name="' . self::F_WAS . '[subject]" value="' . $this->e($lesson['subject']) . '"><datalist id="xsa_cb_subjects">' . $subjects . '</datalist></td><td colspan="' . $span . '">'
            . '<textarea id="xsa_cb_content" class="form-control" name="' . self::F_CONTENT . '" rows="2" maxlength="' . BookRepository::TEXT_LENGTH . '"' . $contentHint[1] . '>' . $this->e($guess['content'] !== '' ? $guess['content'] : $lesson['content']) . '</textarea>'
            . '<input type="hidden" name="' . self::F_WAS . '[content]" value="' . $this->e($lesson['content']) . '"></td></tr>'
            . '<tr><th><label for="xsa_cb_due">' . $this->e($this->txt('cb_due')) . '</label></th><th colspan="' . $span . '"><label for="xsa_cb_task">' . $this->e($this->txt('cb_task')) . '</label></th></tr><tr class="xsa-cb-lesson"><td>'
            . $task
            . '<tr class="xsa-cb-material"><th colspan="' . ($span + 1) . '">' . $this->e($this->txt('cb_material')) . '</th></tr><tr class="xsa-cb-material"><td colspan="' . ($span + 1) . '"><div>' . $material . '</div></td></tr></tfoot></table>'
            . '<p class="xsa-cb-end"><button type="submit" class="btn btn-primary" name="cmd[cbSave]">' . $this->e($this->txt('cb_close_hour')) . '</button> '
            . '<strong class="xsa-cb-closed" hidden>✓ ' . $this->e($this->txt('cb_block_done')) . '</strong>'
            . '<button type="button" class="btn btn-link xsa-cb-open" data-text="' . $this->e($this->txt('cb_without_mark')) . '" hidden></button>'
            . '<span class="xsa-cb-by">' . $this->e($this->enteredBy($day, $block)) . '</span><a href="' . $this->e($this->link('cbHistory', $day, $block)) . '">' . $this->e($this->txt('cb_history_link')) . '</a></p></form>'
            . '<form method="post" id="xsa_cb_material" action="' . $this->e($remove) . '"><input type="hidden" name="cmd[' . MaterialGui::REMOVE . ']" value="1"></form>';
    }

    /** Two cells: "Aufgabe bis" and "Aufgabe" to fill in, or the task chosen from an exercise, which is changed only there. */
    private function task(array $lesson, string $day, string $block, int $span): string
    {
        $was = fn(string $key): string => '<input type="hidden" name="' . self::F_WAS . '[' . $key . ']" value="' . $this->e($lesson[$key]) . '">';
        if ($lesson['ass'] > 0) {
            return '<span id="xsa_cb_due">' . ($lesson['due'] !== '' ? self::date($lesson['due']) : '–') . '</span>'
                . '<input type="hidden" name="' . self::F_DUE . '" value="' . $this->e($lesson['due']) . '">' . $was('due') . '</td><td colspan="' . $span . '">'
                . '<div class="xsa-cb-material"><ul id="xsa_cb_task"><li>' . ExerciseTask::link($lesson, $this->plugin) . '<button type="submit" form="xsa_cb_material" name="' . MaterialGui::F_REMOVE_TASK . '" value="1" title="' . $this->e($this->txt('cb_task_remove')) . '" aria-label="'
                . $this->e($this->txt('cb_task_remove') . ': ' . $lesson['task']) . '">×</button></li></ul></div>'
                . '<input type="hidden" name="' . self::F_TASK . '" value="' . $this->e($lesson['task']) . '">' . $was('task') . '</td></tr>';
        }
        return '<input type="date" id="xsa_cb_due" class="form-control" name="' . self::F_DUE . '" min="' . $day . '" value="' . $this->e($lesson['due']) . '">' . $was('due') . '</td><td colspan="' . $span . '">'
            . '<textarea id="xsa_cb_task" class="form-control" name="' . self::F_TASK . '" rows="1" maxlength="' . BookRepository::TEXT_LENGTH . '">' . $this->e($lesson['task']) . '</textarea>' . $was('task')
            . '<a class="xsa-cb-exc" href="' . $this->e($this->link(MaterialGui::TASK, $day, $block)) . '">' . $this->e($this->txt('cb_exc_choose')) . '</a></td></tr>';
    }

    /**
     * The top of the sheet: back, the day or week, on, "Heute" and the date field.
     *
     * @param array{0: ?string, 1: ?string} $days  the day before and after
     * @param array{0: string, 1: string}   $names their language variables
     */
    private function head(string $command, Plan $plan, string $day, string $title, array $days, array $names, bool $today): string
    {
        return '<div class="xsa-cb-nav xsa-cb-head">'
            . $this->button('‹', $days[0] !== null ? $this->link($command, $days[0]) : null, $this->txt($names[0]))
            . '<strong>' . $this->e($title) . '</strong>'
            . $this->button('›', $days[1] !== null ? $this->link($command, $days[1]) : null, $this->txt($names[1]))
            . ($today ? $this->button($this->txt('cb_today'), $this->link($command, date('Y-m-d'))) : '')
            . ($command === 'cbShow' ? '<span class="xsa-cb-state" role="status"></span>' : '')
            . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbGo')) . '" class="xsa-cb-go">'
            . ($command !== 'cbShow' ? '<input type="hidden" name="' . self::P_VIEW . '" value="' . $command . '">' : '')
            . '<input type="date" class="form-control" name="' . self::P_DAY . '" value="' . $day . '" min="' . $plan->first() . '" max="' . $plan->last() . '" aria-label="' . $this->e($this->txt('cb_go')) . '">'
            . '<button type="submit" class="btn btn-default" name="cmd[cbGo]">' . $this->e($this->txt('cb_go')) . '</button></form></div>';
    }

    /** What the marks mean: above the list, in the statistics and in the setup. @param list<string> $marks */
    private function legend(array $marks): string
    {
        $groups = [];
        foreach ($marks as $mark) {
            $groups[in_array($mark, Marks::CLEARED, true) ? 'later' : 'now'][] = '<li><strong data-mark="' . $mark . '">' . $this->e(Marks::show($mark)) . '</strong> ' . $this->e($this->txt('cb_mark_' . strtolower($mark))) . '</li>';
        }
        $html = '';
        foreach ($groups as $group => $items) {
            $html .= '<ul class="xsa-cb-legend xsa-cb-' . $group . '" aria-label="' . $this->e($this->txt($group === 'later' ? 'cb_col_excuse' : 'cb_col_mark')) . '">' . implode('', $items) . '</ul>';
        }
        return '<div class="xsa-cb-legends">' . $html . '</div>';
    }

    /**
     * @param array{mark: string, minutes: int, note: string} $m as stored
     * @param string $mark the mark to show; "I" goes on from the hour before until somebody changes it
     * @param array{mark?: string, minutes?: int}|null $before the hour before, null: no such column
     */
    private function row(Student $s, array $m, string $mark, bool $tap, ?array $before): string
    {
        $name = self::name($s);
        $id = '[' . $s->id . ']';
        $late = '';
        if ($tap) {
            // an excuse entered with the buttons stays visible beside the tick box
            $other = Marks::isAbsent($m['mark']) && $m['mark'] !== Marks::OPEN || $m['mark'] === Marks::LATE ? ' ' . Marks::show(Marks::text($m['mark'], $m['minutes'])) : '';
            $meaning = $this->e($this->txt('cb_mark_i'));
            $cell = '<span class="xsa-cb-tapping"><label class="xsa-cb-tap"><input type="checkbox" class="xsa-cb-here" name="' . self::F_MARK . $id . '" value="' . Marks::PRESENT . '"'
                . (Marks::isPresent($m['mark']) ? ' checked' : '') . ' aria-label="' . $this->e($name . ', ' . $this->txt('cb_mark_x')) . '">' . $this->e($other) . '</label>'
                . '<span class="xsa-cb-marks"><label title="' . $meaning . '"><input type="checkbox" class="xsa-cb-ignore" name="' . self::F_IGNORE . $id . '" value="1"'
                . ($mark === Marks::IGNORED ? ' checked' : '') . ' aria-label="' . $this->e($name) . ', ' . $meaning . '"><span>' . $this->e(Marks::show(Marks::IGNORED)) . '</span></label></span></span>';
        } else {
            $groups = ['now' => '', 'later' => ''];
            $cell = '<span class="xsa-cb-groups" role="radiogroup" aria-label="' . $this->e($name . ', ' . $this->txt('cb_col_mark')) . '">';
            foreach (Marks::ALL as $code) {
                $meaning = $this->e($this->txt('cb_mark_' . strtolower($code)));
                $groups[in_array($code, Marks::CLEARED, true) ? 'later' : 'now'] .= '<label title="' . $meaning . '"><input type="radio" class="xsa-cb-mark" name="' . self::F_MARK . $id . '" value="' . $code . '"'
                    . ($code === $mark ? ' checked' : '') . ' aria-label="' . $this->e(Marks::show($code)) . ' ' . $meaning . '"><span>' . $this->e(Marks::show($code)) . ($code === Marks::LATE ? '<small class="xsa-cb-late">' . ($m['mark'] === $code && $m['minutes'] > 0 ? $m['minutes'] : '') . '</small>' : '') . '</span></label>';
            }
            $cell .= '<span class="xsa-cb-marks xsa-cb-now">' . $groups['now'] . '</span><span class="xsa-cb-marks xsa-cb-later">' . $groups['later'] . '</span></span>';
            $late = '<span class="xsa-cb-minutes"' . ($m['mark'] === Marks::LATE ? '' : ' hidden') . '><input type="number" inputmode="numeric" class="form-control" min="0" max="' . Marks::MAX_MINUTES . '" name="' . self::F_MINUTES . $id . '" value="'
                . ($m['minutes'] > 0 ? $m['minutes'] : '') . '" aria-label="' . $this->e($name . ', ' . $this->txt('cb_minutes')) . '"> ' . $this->e($this->txt('cb_minutes_short')) . '</span>';
        }
        $last = $before['mark'] ?? '';
        return '<tr><th scope="row">' . $this->nameLink($s) . '<input type="hidden" name="' . self::F_ROWS . '[]" value="' . $s->id . '">'
            . '<input type="hidden" name="' . self::F_WAS . '[mark]' . $id . '" value="' . $this->e($m['mark'] . ':' . $m['minutes']) . '">'
            . '<input type="hidden" name="' . self::F_WAS . '[note]' . $id . '" value="' . $this->e($m['note']) . '"></th>'
            . ($before !== null ? '<td class="xsa-cb-before">' . ($last !== '' ? '<span data-mark="' . $last . '" title="' . $this->e($this->txt('cb_mark_' . strtolower($last))) . '">'
                . $this->e(Marks::show(Marks::text($last, $before['minutes'] ?? 0))) . '</span>' : '') . '</td>' : '')
            . '<td class="xsa-cb-cell" data-mark="' . $mark . '">' . $cell . '</td>'
            . '<td class="xsa-cb-remark"><div>' . $late . '<input type="text" class="form-control xsa-cb-note" maxlength="' . BookRepository::TEXT_LENGTH . '" autocomplete="off" name="' . self::F_NOTE . $id . '" value="' . $this->e($m['note'])
            . '" aria-label="' . $this->e($name . ', ' . $this->txt('cb_col_note')) . '"></div></td></tr>';
    }

    /** Date field beside the day: to that day, else the nearest one of the class book. */
    private function go(): never
    {
        $plan = $this->repo->plan($this->entryId);
        $asked = self::string($this->body()[self::P_DAY] ?? null);
        if (Plan::isDate($asked)) {
            $day = $plan->nearest($asked);
            if ($day !== null && $day !== $asked) {
                $this->message('info', sprintf($this->txt('cb_nearest'), self::date($asked), self::date($day)));
            }
            $this->ctrl->setParameter($this->gui, self::P_DAY, $day);
        }
        $view = self::string($this->body()[self::P_VIEW] ?? null);
        $this->redirect(in_array($view, ['cbWeek', 'cbWeekMarks', 'cbHistory'], true) ? $view : 'cbShow');
    }

    /** "Stunde abschließen": saves and closes the hour if nobody is without a mark. */
    private function save(): never
    {
        $error = $this->store(true);
        if ($error !== null) {
            $this->message('failure', $this->txt($error));
        } else {
            $this->message('success', $this->txt('cb_hour_closed') . $this->toldClass($this->tell(true)));
        }
        if ($error !== 'cb_day_gone') {
            $this->ctrl->setParameter($this->gui, self::P_DAY, $this->query(self::P_DAY));
            $this->ctrl->setParameter($this->gui, self::P_BLOCK, $this->query(self::P_BLOCK));
        }
        $this->redirect('cbShow');
    }

    /** Shows a closed hour to the class. @return array{news: bool, task: bool, hint: ?string} */
    private function tell(bool $begin): array
    {
        return (new ClassShare($this->dic->database(), $this->plugin))
            ->tell($this->entryId, $this->gui->getEntry()->objId, $this->query(self::P_DAY), $this->query(self::P_BLOCK), $this->userId, $begin);
    }

    /** The news of the group are off: a link to switch them on, or whom to ask. HTML. */
    private function newsOff(): string
    {
        $may = (new ClassShare($this->dic->database(), $this->plugin))->mayTurnNewsOn($this->gui->getEntry()->objId);
        return $this->e($this->txt(ClassShare::NEWS_OFF)) . ' '
            . ($may ? '<a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, 'cbNewsOn')) . '">' . $this->e($this->txt('cb_share_news_turn_on')) . '</a>' : $this->e($this->txt('cb_share_news_ask')));
    }

    private function newsOn(): never
    {
        $share = new ClassShare($this->dic->database(), $this->plugin);
        $may = $share->mayTurnNewsOn($this->gui->getEntry()->objId);
        $share->turnNewsOn($this->gui->getEntry()->objId);
        $this->message($may ? 'success' : 'info', $this->txt($may ? 'cb_share_news_turned_on' : 'cb_share_news_ask'));
        $this->redirect('cbShow');
    }

    /** @param array{news: bool, task: bool, hint: ?string} $told */
    private function toldClass(array $told): string
    {
        $key = match (true) {
            $told['news'] && $told['task'] => 'cb_told_both',
            $told['news'] => 'cb_told_news',
            $told['task'] => 'cb_told_task',
            default => null,
        };
        return ($key !== null ? ' ' . $this->txt($key) : '') . ($told['hint'] === ClassShare::NEWS_OFF ? ' ' . $this->newsOff() : ($told['hint'] !== null ? ' ' . $this->txt($told['hint']) : ''));
    }

    /**
     * Saving in between, shortly after every change (user decision 2026-12-27).
     * Answers with the hour as it is stored now, so that the page also shows
     * what somebody else has entered in the meantime.
     */
    private function auto(): never
    {
        $day = $this->query(self::P_DAY);
        $block = $this->query(self::P_BLOCK);
        $error = $this->store(false);
        $answer = ['error' => $error];
        if ($error === null) {
            $this->tell($this->lessonChanged);
            $lesson = $this->repo->lessons($this->entryId, $day, $day)[$day][$block] ?? BookRepository::NO_LESSON;
            $answer = [
                'time' => date('H:i'),
                'closed' => isset($this->repo->closed($this->entryId, $day, $day)[$day][$block]),
                'marks' => (object) ($this->repo->marks($this->entryId, $day, $day)[$day][$block] ?? []),
                'lesson' => array_intersect_key($lesson, self::LESSON),
                'by' => $this->enteredBy($day, $block),
            ];
        }
        $this->answer($answer);
    }

    private function answer(array $answer): never
    {
        $http = $this->dic->http();
        $http->saveResponse($http->response()
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody(\ILIAS\Filesystem\Stream\Streams::ofString((string) json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE))));
        $http->sendResponse();
        $http->close();
        exit;
    }

    /** Stores what was changed on the page; an open hour may be incomplete. @return string|null language variable of an error */
    private function store(bool $close): ?string
    {
        $day = $this->query(self::P_DAY);
        $block = $this->query(self::P_BLOCK);
        $plan = $this->repo->plan($this->entryId);
        if (!Plan::isDate($day) || !$plan->isDay($day) || !Blocks::isKey($block)) {
            return 'cb_day_gone';
        }
        $marks = $this->repo->marks($this->entryId, $day, $day)[$day] ?? [];
        $lessons = $this->repo->lessons($this->entryId, $day, $day)[$day] ?? [];
        $blocks = (new ClassBookSettings())->blocks()->forDay(array_map('strval', array_keys($marks + $lessons)));
        if (!isset($blocks[$block])) {
            return 'cb_day_gone';
        }
        $marks = $marks[$block] ?? [];
        $closed = isset($this->repo->closed($this->entryId, $day, $day)[$day][$block]);
        $body = $this->body();
        $was = is_array($body[self::F_WAS] ?? null) ? $body[self::F_WAS] : [];
        $known = [];
        foreach ([...$this->editor()->students(), ...$this->editor()->archivedStudents()] as $s) {
            $known[$s->id] = true;
        }
        $rows = array_values(array_filter(
            array_map('intval', is_array($body[self::F_ROWS] ?? null) ? $body[self::F_ROWS] : []),
            static fn(int $id): bool => isset($known[$id])
        ));
        $tap = $this->repo->settings($this->entryId)['mode'] === BookRepository::MODE_TAP;
        $ticked = is_array($body[self::F_MARK] ?? null) ? $body[self::F_MARK] : [];
        $ignore = is_array($body[self::F_IGNORE] ?? null) ? $body[self::F_IGNORE] : [];
        $taken = false;
        foreach ($rows as $id) {
            [$wasMark, $wasMinutes] = explode(':', self::string($was['mark'][$id] ?? null) . ':0');
            $wasMinutes = (int) $wasMinutes;
            $wasNote = self::string($was['note'][$id] ?? null);
            if ($tap) {
                [$mark, $minutes] = [isset($ignore[$id]) ? Marks::IGNORED : self::tapped($wasMark, isset($ticked[$id]), ($close || $closed) && $ticked !== []), $wasMinutes];
            } else {
                $mark = Marks::clean(self::string($ticked[$id] ?? null));
                $minutes = $mark === Marks::LATE ? max(0, min(Marks::MAX_MINUTES, (int) self::string($body[self::F_MINUTES][$id] ?? null))) : 0;
            }
            $note = mb_substr(self::string($body[self::F_NOTE][$id] ?? null), 0, BookRepository::TEXT_LENGTH);
            $markChanged = $mark !== $wasMark || $minutes !== $wasMinutes;
            // what was not changed here stays as it is now
            $now = $marks[$id] ?? ['mark' => '', 'minutes' => 0, 'note' => '', 'excuse' => ''];
            if (!$markChanged) {
                [$mark, $minutes] = [$now['mark'], $now['minutes']];
            }
            $new = ['mark' => $mark, 'minutes' => $minutes, 'note' => $note !== $wasNote ? $note : $now['note'], 'excuse' => $mark === Marks::LATE ? $now['excuse'] : ''];
            if ($new !== $now) {
                $this->repo->enter($this->entryId, $day, $block, $this->userId);
                $this->repo->saveMark($this->entryId, $day, $block, $id, $new['mark'], $new['minutes'], $new['note'], $this->userId, $new['excuse']);
                $this->logMark($day, $block, $id, $now, $new);
                $taken = $taken || $new['mark'] === '' && $now['mark'] !== '';
            }
            $marks[$id] = $new;
        }
        $now = $lessons[$block] ?? BookRepository::NO_LESSON;
        $lesson = $now;
        foreach (self::LESSON as $key => $field) {
            if ($now['ass'] > 0 && ($key === 'task' || $key === 'due')) {
                continue; // changed only in the exercise
            }
            // browsers send line breaks as CR LF
            $value = str_replace("\r\n", "\n", self::string($body[$field] ?? null));
            if ($value !== str_replace("\r\n", "\n", self::string($was[$key] ?? null))) {
                $lesson[$key] = $key !== 'due' || Plan::isDate($value) ? $value : '';
            }
        }
        if ($lesson !== $now) {
            $this->lessonChanged = true;
            $this->repo->enter($this->entryId, $day, $block, $this->userId);
            foreach (array_keys(self::LESSON) as $key) {
                $this->repo->log($this->entryId, $day, $block, 0, $key, $now[$key], $lesson[$key], $this->userId);
            }
            $this->repo->saveLesson($this->entryId, $day, $block, $lesson, $this->userId);
        }
        if ($close) {
            if ($rows === [] || array_filter($rows, static fn(int $id): bool => $marks[$id]['mark'] === '') !== []) {
                return 'cb_incomplete';
            }
            $this->repo->close($this->entryId, $day, $block, $this->userId);
        } elseif ($closed && $taken) {
            $this->repo->reopen($this->entryId, $day, $block);
        }
        if (!isset($this->repo->marks($this->entryId, $day, $day)[$day][$block]) && !isset($this->repo->lessons($this->entryId, $day, $day)[$day][$block])) {
            $this->repo->forget($this->entryId, $day, $block);
        }
        return null;
    }

    /** @param array{mark: string, minutes: int, note: string, excuse: string} $old @param array{mark: string, minutes: int, note: string, excuse: string} $new */
    private function logMark(string $day, string $block, int $studentId, array $old, array $new): void
    {
        $this->repo->log($this->entryId, $day, $block, $studentId, 'mark', Marks::text($old['mark'], $old['minutes'], $old['excuse']), Marks::text($new['mark'], $new['minutes'], $new['excuse']), $this->userId);
        $this->repo->log($this->entryId, $day, $block, $studentId, 'note', $old['note'], $new['note'], $this->userId);
    }

    /** Tapping: a tick is "x"; once the hour is closed, everybody else without a mark is absent ("F"). */
    public static function tapped(string $was, bool $ticked, bool $closed): string
    {
        $was = $was === Marks::IGNORED ? '' : $was;
        if ($ticked) {
            return Marks::isPresent($was) ? $was : Marks::PRESENT;
        }
        if (Marks::isAbsent($was)) {
            return $was;
        }
        return $closed ? Marks::OPEN : '';
    }

    // ---------------------------------------------------------------------
    // Woche: the class book to read
    // ---------------------------------------------------------------------

    /** The week in two views: the lessons as in a class book, or the attendance of everybody at a glance. */
    private function week(bool $attendance): string
    {
        $plan = $this->repo->plan($this->entryId);
        $day = $this->currentDay($plan);
        if ($day === null) {
            return $this->withoutDays($plan);
        }
        $monday = Plan::monday($day);
        $days = $plan->week($day);
        $marks = $this->repo->marks($this->entryId, $monday, Plan::add($monday, 6));
        $lessons = $this->repo->lessons($this->entryId, $monday, Plan::add($monday, 6));
        $command = $attendance ? 'cbWeekMarks' : 'cbWeek';
        $views = '';
        foreach (['cbWeek' => 'cb_view_lessons', 'cbWeekMarks' => 'cb_col_mark'] as $view => $key) {
            $views .= '<a href="' . $this->e($this->link($view, $day)) . '" class="xsa-cb-block' . ($view === $command ? ' xsa-cb-active" aria-current="true' : '') . '">' . $this->e($this->txt($key)) . '</a>';
        }
        return Intro::html($this->plugin, 'cb_week_info')
            . $this->head($command, $plan, $day, self::date($days[0], 'd.m.') . ' – ' . self::date($days[count($days) - 1]), [$plan->previous($monday), $plan->next(Plan::add($monday, 6))],
                ['cb_previous_week', 'cb_next_week'], !in_array(date('Y-m-d'), $days, true) && $plan->isDay(date('Y-m-d')))
            . '<nav class="xsa-cb-blocks" aria-label="' . $this->e($this->txt('cb_view')) . '">' . $views . '</nav>'
            . ($attendance ? $this->weekMarks($days, $marks) : $this->weekLessons($days, $marks, $lessons, $this->repo->closed($this->entryId, $monday, Plan::add($monday, 6))));
    }

    /**
     * Day by day, only the hours entered; the others are links in one line.
     *
     * @param list<string> $days
     */
    private function weekLessons(array $days, array $marks, array $lessons, array $closed): string
    {
        $blocks = (new ClassBookSettings())->blocks();
        $authors = $this->repo->authors($this->entryId, $days[0] ?? '', $days[count($days) - 1] ?? '');
        $rows = '';
        foreach ($days as $d) {
            $rows .= '<tr class="xsa-cb-dayrow"><th colspan="5" scope="colgroup">' . $this->e($this->dayName($d) . ', ' . self::date($d, 'd.m.'))
                . (isset($authors[$d]) ? '<a class="xsa-cb-changes" href="' . $this->e($this->link('cbHistory', $d)) . '">' . $this->e($this->txt('cb_history')) . '</a>' : '') . '</th></tr>';
            $open = [];
            foreach (array_keys($blocks->forDay(array_map('strval', array_keys(($marks[$d] ?? []) + ($lessons[$d] ?? []))))) as $key) {
                $key = (string) $key;
                $link = '<a href="' . $this->e($this->link('cbShow', $d, $key)) . '">' . $this->e(Blocks::label($key)) . '</a>';
                if (!isset($marks[$d][$key]) && !isset($lessons[$d][$key])) {
                    $open[] = $link;
                    continue;
                }
                $lesson = $lessons[$d][$key] ?? BookRepository::NO_LESSON;
                [$absent, $notes] = $this->summary($marks[$d][$key] ?? []);
                $rows .= '<tr><td class="xsa-cb-hour">' . $link . (isset($closed[$d][$key]) ? '' : '<small>' . $this->e($this->txt('cb_open_short')) . '</small>') . '</td><td><strong>' . $this->e($lesson['subject']) . '</strong>' . (isset($authors[$d][$key]) ? '<small title="' . $this->e($this->txt('cb_entered_by_title')) . '">' . $this->e($this->texts->userName($authors[$d][$key]['user'])) . '</small>' : '') . '</td><td>' . nl2br($this->e($lesson['content'])) . $this->homework($lesson) . '</td>'
                    . '<td data-label="' . $this->e($this->txt('cb_col_absent')) . '">' . $absent . '</td><td data-label="' . $this->e($this->txt('cb_col_notes')) . '">' . $notes . '</td></tr>';
            }
            if ($open !== []) {
                $rows .= '<tr class="xsa-cb-notyet"><td colspan="5">' . $this->e($this->txt('cb_not_entered')) . ' ' . implode(' ', $open) . '</td></tr>';
            }
        }
        return '<table class="xsa-cb-table xsa-cb-week"><thead><tr><th>' . $this->e($this->txt('cb_hour')) . '</th><th>'
            . $this->e($this->txt('cb_subject')) . '</th><th>' . $this->e($this->txt('cb_content')) . '</th><th>' . $this->e($this->txt('cb_col_absent')) . '</th><th>'
            . $this->e($this->txt('cb_col_notes')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    /** Task and material of an hour below its content. */
    private function homework(array $lesson): string
    {
        $html = '';
        if ($lesson['task'] !== '' || $lesson['due'] !== '') {
            $html .= '<div class="xsa-cb-homework"><strong>' . $this->e($this->texts->taskLabel($lesson)) . '</strong> ' . ($lesson['ass'] > 0 ? ExerciseTask::link($lesson, $this->plugin) : nl2br($this->e($lesson['task']))) . '</div>';
        }
        $files = new Material($this->plugin);
        foreach ($lesson['material'] as $m) {
            $html .= '<div class="xsa-cb-homework">' . $files->link($m) . '</div>';
        }
        return $html;
    }

    // ---------------------------------------------------------------------
    // Who made the entries, and what was changed later (user message 2026-12-27)
    // ---------------------------------------------------------------------

    /** "Eingetragen von …" of an hour, empty before the first entry. */
    private function enteredBy(string $day, string $block): string
    {
        $author = $this->repo->authors($this->entryId, $day, $day)[$day][$block] ?? null;
        return $author === null ? '' : sprintf($this->txt('cb_entered_by'), $this->texts->userName($author['user']), date('d.m.Y H:i', $author['time']));
    }

    /** One day: who made the entries of every hour, below it every later change, newest first. */
    private function history(): string
    {
        $plan = $this->repo->plan($this->entryId);
        $day = $this->currentDay($plan);
        if ($day === null) {
            return $this->withoutDays($plan);
        }
        $rows = '';
        $authors = $this->repo->authors($this->entryId, $day, $day)[$day] ?? [];
        uksort($authors, static fn(int|string $a, int|string $b): int => (int) $a <=> (int) $b);
        foreach ($authors as $block => $author) {
            $rows .= '<tr><td class="xsa-cb-hour"><a href="' . $this->e($this->link('cbShow', $day, (string) $block)) . '">' . $this->e(Blocks::label((string) $block)) . '</a></td><td>'
                . $this->e($this->texts->userName($author['user'])) . '</td><td>' . date('d.m.Y H:i', $author['time']) . '</td></tr>';
        }
        $entered = $rows === '' ? '' : '<table class="xsa-cb-table xsa-cb-week xsa-cb-entered"><thead><tr><th>' . $this->e($this->txt('cb_hour')) . '</th><th>' . $this->e($this->txt('cb_entered_by_title')) . '</th><th>' . $this->e($this->txt('cb_when')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';

        $names = [];
        foreach ([...$this->editor()->students(), ...$this->editor()->archivedStudents()] as $s) {
            $names[$s->id] = self::name($s);
        }
        $rows = '';
        foreach (Changes::together($this->repo->changes($this->entryId, $day)) as $c) {
            $what = $c['student'] > 0 ? '<strong>' . $this->e($names[$c['student']] ?? '–') . '</strong>' . ($c['field'] === 'note' ? ', ' . $this->e($this->txt('cb_col_note')) : '')
                : $this->e($this->txt('cb_' . $c['field']));
            $rows .= '<tr><td>' . date('d.m.Y H:i', $c['time']) . '</td><td>' . $this->e($this->texts->userName($c['user'])) . '</td><td>' . $this->e(implode(', ', array_map(Blocks::label(...), $c['blocks']))) . '</td>'
                . '<td>' . $what . '</td><td>' . $this->value($c['field'], $c['old']) . ' <span class="xsa-cb-arrow" aria-label="' . $this->e($this->txt('cb_changed_to')) . '">→</span> ' . $this->value($c['field'], $c['new']) . '</td></tr>';
        }
        $previous = $plan->previous($day);
        $next = $plan->next($day);
        return Intro::html($this->plugin, 'cb_history_info')
            . $this->head('cbHistory', $plan, $day, $this->dayName($day) . ', ' . self::date($day), [$previous, $next], ['cb_previous_day', 'cb_next_day'], $day !== date('Y-m-d') && $plan->isDay(date('Y-m-d')))
            . $entered
            . '<table class="xsa-cb-table xsa-cb-week xsa-cb-log"><thead><tr><th>' . $this->e($this->txt('cb_when')) . '</th><th>' . $this->e($this->txt('cb_who')) . '</th><th>' . $this->e($this->txt('cb_hour')) . '</th><th colspan="2">' . $this->e($this->txt('cb_change')) . '</th></tr></thead><tbody>'
            . ($rows !== '' ? $rows : '<tr><td colspan="5">' . $this->e($this->txt($entered === '' ? 'cb_history_empty' : 'cb_history_none')) . '</td></tr>') . '</tbody></table>';
    }

    /** A value of the history: a mark in its colour, a text in quotes, "leer" for nothing. */
    private function value(string $field, string $value): string
    {
        if ($value === '') {
            return '<em>' . $this->e($this->txt('cb_empty_value')) . '</em>';
        }
        if ($field === 'due') {
            return self::date($value);
        }
        return $field === 'mark' ? '<span class="xsa-cb-chip" data-mark="' . $this->e($value[0]) . '">' . $this->e(Marks::show($value)) . '</span>' : '„' . nl2br($this->e($value)) . '“';
    }

    /**
     * Everybody in a row, the hours of the week in columns.
     *
     * @param list<string> $days
     */
    private function weekMarks(array $days, array $marks): string
    {
        $blocks = (new ClassBookSettings())->blocks();
        $top = '<th rowspan="2">' . $this->e($this->txt('sbm_col_student')) . '</th>';
        $hours = '';
        $columns = [];
        foreach ($days as $d) {
            $ofDay = array_map('strval', array_keys($blocks->forDay(array_map('strval', array_keys($marks[$d] ?? [])))));
            $top .= '<th colspan="' . count($ofDay) . '" class="xsa-cb-first">' . $this->e(mb_substr($this->dayName($d), 0, 2) . ' ' . self::date($d, 'd.m.')) . '</th>';
            foreach ($ofDay as $i => $key) {
                $columns[] = [$d, $key, $i === 0 ? ' class="xsa-cb-first"' : ''];
                $label = str_replace(['./', '.–', '.'], ['/', '–', ''], Blocks::label($key));
                $hours .= '<th' . ($i === 0 ? ' class="xsa-cb-first"' : '') . '><a href="' . $this->e($this->link('cbShow', $d, $key)) . '" aria-label="' . $this->e($this->dayName($d) . ' ' . Blocks::label($key)) . '">' . $label . '</a></th>';
            }
        }
        $all = [];
        foreach ($marks as $ofDay) {
            foreach ($ofDay as $students) {
                $all += $students;
            }
        }
        $rows = '';
        foreach ($this->studentsOf($all) as $s) {
            $rows .= '<tr><th scope="row">' . $this->nameLink($s) . '</th>';
            foreach ($columns as [$d, $key, $class]) {
                $m = $marks[$d][$key][$s->id] ?? ['mark' => '', 'minutes' => 0, 'note' => ''];
                $title = $m['mark'] === '' ? $m['note'] : implode(', ', array_filter([$this->txt('cb_mark_' . strtolower($m['mark'])), $m['note']], static fn(string $t): bool => $t !== ''));
                $rows .= '<td' . $class . '>' . ($m['mark'] !== '' ? '<span data-mark="' . $m['mark'] . '" title="' . $this->e($title) . '">' . $this->e(Marks::show($m['mark']))
                    . ($m['mark'] === Marks::LATE && $m['minutes'] > 0 ? '<small>' . $m['minutes'] . '</small>' : '') . '</span>' : '') . '</td>';
            }
            $rows .= '</tr>';
        }
        return '<div class="xsa-cb-bar">' . $this->legend(Marks::ALL) . '</div>'
            . '<div class="xsa-cb-scroll xsa-cb-sheet"><table class="xsa-cb-table xsa-cb-matrix"><thead><tr>' . $top . '</tr><tr>' . $hours . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * @param array<int, array{mark: string, minutes: int, note: string}> $marks
     * @return array{0: string, 1: string} HTML: who is absent, late ones and remarks
     */
    private function summary(array $marks): array
    {
        $absent = [];
        $notes = [];
        foreach ($this->studentsOf($marks) as $s) {
            $m = $marks[$s->id] ?? null;
            if ($m === null) {
                continue;
            }
            $name = $this->e(self::name($s));
            $mark = $m['mark'] === '' ? '' : '<span class="xsa-cb-chip" data-mark="' . $m['mark'] . '" title="' . $this->e($this->txt('cb_mark_' . strtolower($m['mark']))) . '">' . $this->e(Marks::show(Marks::text($m['mark'], $m['minutes']))) . '</span> ';
            if (Marks::isAbsent($m['mark'])) {
                $absent[] = $mark . $name;
            }
            if ($m['note'] !== '' || $m['mark'] === Marks::LATE) {
                $notes[] = ($m['mark'] === Marks::LATE ? $mark : '') . $name . ($m['note'] !== '' ? ': ' . $this->e($m['note']) : '');
            }
        }
        $entered = array_filter($marks, static fn(array $m): bool => Marks::counts($m['mark'])) !== [];
        $list = static fn(array $items): string => $items === [] ? '' : '<div>' . implode('</div><div>', $items) . '</div>';
        return [$absent !== [] ? $list($absent) : ($entered ? '–' : ''), $list($notes)];
    }

    // ---------------------------------------------------------------------
    // Entschuldigen: working off a pile of excuses (user message 2026-12-27)
    // ---------------------------------------------------------------------

    /**
     * The days missed, of one student or of everybody: a tap on E, A or U
     * holds for all hours missed that day. Late arrivals have a view of their
     * own and stay "V" with their minutes once excused.
     */
    private function excuse(string $view): string
    {
        $lateOnly = $view === 'cbExcuseLate';
        $marks = $this->repo->marks($this->entryId, '0000-00-00', '9999-12-31');
        $absences = Absences::days($marks);
        $students = $this->studentsOf($absences);
        $asked = (int) $this->query(self::P_STUDENT);
        $at = null;
        foreach ($students as $i => $s) {
            $at = $s->id === $asked ? $i : $at;
        }
        $one = $at !== null;

        $rows = '';
        $count = [0, 0];
        foreach ($one ? [$students[$at]] : $students as $s) {
            $days = $absences[$s->id] ?? [];
            if (!$one) {
                $days = array_filter($days, static fn(array $d): bool => $d['late'] === $lateOnly && ($view !== 'cbExcuse' || $d['open']));
                if ($lateOnly) {
                    $days = array_map(static fn(array $d): array => ['open' => $d['choice'] === Marks::OPEN] + $d, $days);
                }
            }
            $open = count(array_filter($days, static fn(array $d): bool => $d['open']));
            $count = [$count[0] + ($open > 0 ? 1 : 0), $count[1] + $open];
            if ($days !== []) {
                $rows .= $this->excuseRows($s, $days, $open, $one);
            }
        }

        $choices = '<option value="' . $this->e($this->studentLink(null)) . '">' . $this->e($this->txt('cb_excuse_everybody')) . '</option>';
        foreach ($students as $s) {
            $choices .= '<option value="' . $this->e($this->studentLink($s->id)) . '"' . ($s->id === $asked ? ' selected' : '') . '>' . $this->e(self::name($s)) . '</option>';
        }
        $choose = '<select class="form-control xsa-cb-choose" aria-label="' . $this->e($this->txt('sbm_col_student')) . '" autocomplete="off">' . $choices . '</select>';
        $title = ($count[1] > 0 ? sprintf($this->txt($lateOnly ? 'cb_excuse_late_open' : 'cb_excuse_open'), $count[1], $count[0]) : $this->txt($lateOnly ? 'cb_excuse_late_none' : 'cb_excuse_none_open'));
        $due = (new ClassBookSettings())->dueDays();
        if ($due > 0 && !$lateOnly) {
            $title .= ' · ' . sprintf($this->txt('cb_excuse_due'), $due);
        }
        $views = '';
        if (!$one) {
            foreach (['cbExcuse' => 'cb_excuse_view_open', 'cbExcuseAll' => 'cb_excuse_view_all', 'cbExcuseLate' => 'cb_excuse_view_late'] as $command => $key) {
                $views .= '<a href="' . $this->e($this->ctrl->getLinkTarget($this->gui, $command)) . '" class="xsa-cb-block' . ($command === $view ? ' xsa-cb-active" aria-current="true' : '') . '">' . $this->e($this->txt($key)) . '</a>';
            }
            $views = '<nav class="xsa-cb-sort" aria-label="' . $this->e($this->txt('cb_view')) . '">' . $views . '</nav>';
        }
        $summary = '';
        $report = '';
        $auto = $this->ctrl->getFormAction($this->gui, 'cbExcuseAuto');
        if ($one) {
            $summary = '<div class="xsa-cb-summary">' . $this->studentSummary($students[$at], $marks) . '</div>';
            $report = $this->reportLink($students[$at]->id);
            $this->ctrl->setParameter($this->gui, self::P_STUDENT, $asked);
            $auto = $this->ctrl->getFormAction($this->gui, 'cbExcuseAuto');
            $this->ctrl->setParameter($this->gui, self::P_STUDENT, null);
        }
        $messages = '';
        foreach (['saving' => 'cb_saving', 'saved' => 'cb_saved_at', 'failed' => 'cb_not_saved', 'gone' => 'cb_excuse_gone', 'out' => 'cb_logged_out'] as $name => $key) {
            $messages .= ' data-' . $name . '="' . $this->e($this->txt($key)) . '"';
        }
        $go = fn(int $i): ?string => isset($students[$i]) ? $this->studentLink($students[$i]->id) : null;
        return Intro::html($this->plugin, 'cb_excuse_info')
            . '<div class="xsa-cb-nav xsa-cb-head">' . ($one ? $this->button('‹', $go($at - 1), $this->txt('cb_excuse_previous')) : '')
            . ($one ? $choose : '<strong>' . $this->e($title) . '</strong>') . ($one ? $this->button('›', $go($at + 1), $this->txt('cb_excuse_next')) : '')
            . '<span class="xsa-cb-state" role="status"></span>'
            . ($one ? '' : $choose) . $views . $report . '</div>'
            . ($one ? $summary : '<div class="xsa-cb-bar">' . $this->legend([Marks::OPEN, ...Marks::CLEARED]) . '</div>')
            . '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbExcuse')) . '" class="xsa-cb-form xsa-cb-excuses" data-excuse data-auto="' . $this->e($auto) . '"' . $messages . '>'
            . '<table class="xsa-cb-table xsa-cb-week"><thead><tr><th>' . $this->e($this->txt('cb_col_day')) . '</th><th>' . $this->e($this->txt('cb_col_missed')) . '</th><th>' . $this->e($this->txt('cb_col_excuse')) . '</th><th>' . $this->e($this->txt('cb_col_note')) . '</th></tr></thead>'
            . ($rows !== '' ? $rows : '<tbody><tr class="xsa-cb-nothing"><td colspan="4">' . $this->e($this->txt(match (true) {
                $one || $view === 'cbExcuseAll' => 'cb_excuse_no_days',
                $lateOnly => 'cb_excuse_no_late',
                default => 'cb_excuse_all_done',
            })) . '</td></tr></tbody>') . '</table></form>';
    }

    /** The report from all modules, only for class teachers. */
    private function reportLink(int $studentId): string
    {
        if (!StudentReport::mayRead($this->gui->getEntry()->objId, (int) $this->dic->user()->getId())) {
            return '';
        }
        $this->ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, ClassListsTab::PARAM_STUDENT, $studentId);
        $link = ReturnTo::link($this->gui, 'classes_report', 'cbExcuse');
        $this->ctrl->setParameterByClass(\ilSchoolAdministrationManageGUI::class, ClassListsTab::PARAM_STUDENT, null);
        return $this->button($this->txt('rep_title'), $link, $this->txt('rep_title'));
    }

    /**
     * What a talk or a certificate needs: how many days, and which. Counted
     * like the statistics, over all periods.
     */
    private function studentSummary(Student $s, array $marks): string
    {
        $own = Statistics::ofStudents($marks, $this->repo->closed($this->entryId, '0000-00-00', '9999-12-31'), $this->repo->lessons($this->entryId, '0000-00-00', '9999-12-31'))[$s->id] ?? [];
        $counts = Statistics::count($own);
        $dates = Statistics::dates($own);
        $absent = Statistics::absent($counts);
        $excused = $counts['E'] + $counts['A'];

        $number = fn(int $n, string $label, string $mark, string $more = ''): string => '<li' . ($n > 0 ? ' data-mark="' . $mark . '"' : '') . '><strong>' . $n . '</strong> ' . $this->e($label) . ($more !== '' ? '<small>' . $this->e($more) . '</small>' : '') . '</li>';
        $html = '<ul class="xsa-cb-numbers">' . $number($absent, $this->txt('cb_sum_absent'), 'all')
            . $number($excused, $this->txt('cb_mark_e'), 'E', $counts['A'] > 0 ? sprintf($this->txt('cb_sum_certificate'), $counts['A']) : '')
            . $number($counts['U'], $this->txt('cb_mark_u'), 'U') . $number($counts['F'], $this->txt('cb_sum_open'), 'F')
            . $number($counts['partly'], $this->txt('cb_sum_partly'), 'partly') . $number($counts['minutes'], $this->txt('cb_sum_minutes'), 'V', $counts['V'] > 0 ? sprintf($this->txt('cb_sum_times'), $counts['V']) . ($counts['VE'] > 0 ? ', ' . sprintf($this->txt('cb_sum_late_excused'), $counts['VE']) : '') : '') . '</ul>';
        $html .= $this->letterBox($counts, $dates, $own);
        $striking = '';
        foreach (Patterns::find($own) as $p) {
            $striking .= '<li>' . $this->e($this->texts->pattern($p, true)) . '</li>';
        }
        if ($striking !== '') {
            $html .= '<div class="xsa-cb-patterns"><strong>' . $this->e($this->txt('cb_striking')) . '</strong><ul>' . $striking . '</ul></div>';
        }
        return $html;
    }

    /**
     * A box with the dates for a letter: one line per kind with every date
     * written out and a button that copies only the dates. The days with a
     * certificate are named once more as part of the excused ones.
     *
     * @param array<string, int> $counts from Statistics::count()
     * @param array<string, list<string>> $dates from Statistics::dates()
     * @param list<array<string, mixed>> $marks the marks behind them
     */
    private function letterBox(array $counts, array $dates, array $marks): string
    {
        $rows = '';
        $copy = $this->e($this->txt('cb_copy_dates'));
        foreach ($this->texts->dateLines($counts, $dates, $marks) as [$label, $days]) {
            $list = $this->e($days);
            $rows .= '<div class="xsa-cb-letterrow"><p><strong>' . $this->e($label) . '</strong> ' . $list . '</p>'
                . '<button type="button" class="btn btn-default xsa-cb-copy" data-copy="' . $list . '" data-copied="' . $this->e($this->txt('abs_summary_copied')) . '" aria-label="' . $this->e($label) . ' ' . $copy . '">' . $copy . '</button></div>';
        }
        return $rows !== '' ? '<div class="xsa-cb-letterbox">' . $rows . '</div>' : '';
    }

    /** @param array<string, array> $days from Absences::days() */
    private function excuseRows(Student $s, array $days, int $open, bool $one): string
    {
        $name = self::name($s);
        $rows = '';
        foreach ($days as $day => $d) {
            $label = $name . ', ' . self::date($day);
            $rows .= '<tr data-student="' . $s->id . '" data-day="' . $day . '" data-was-mark="' . $this->e($d['choice']) . '" data-was-note="' . $this->e($d['note']) . '"' . ($d['open'] ? ' data-open' : '') . '>'
                . '<td class="xsa-cb-hour"><a href="' . $this->e($this->link('cbShow', $day, (string) array_key_first($d['blocks']))) . '">' . $this->e(mb_substr($this->dayName($day), 0, 2) . ' ' . self::date($day, 'd.m.y')) . '</a></td>'
                . '<td class="xsa-cb-missed">' . $this->missed($d) . '</td>'
                . '<td class="xsa-cb-choice">' . $this->excuseButtons($s->id . '_' . $day, $d['choice'], $label) . '</td>'
                . '<td class="xsa-cb-reason">' . '<input type="text" class="form-control xsa-cb-note" maxlength="' . BookRepository::TEXT_LENGTH . '" autocomplete="off" value="' . $this->e($d['note']) . '" aria-label="' . $this->e($label . ', ' . $this->txt('cb_col_note')) . '"></td></tr>';
        }
        if ($one && $open < 2) {
            return '<tbody>' . $rows . '</tbody>';
        }
        $head = '<tr class="xsa-cb-dayrow"' . ($open > 1 ? ' data-all' : '') . '><th colspan="2">' . ($one ? '' : $this->nameLink($s)) . ($open > 1 ? ' <span class="xsa-cb-foreach">' . $this->e(sprintf($this->txt('cb_excuse_for_all'), $open)) . '</span>' : '') . '</th>'
            . '<th class="xsa-cb-choice">' . ($open > 1 ? $this->excuseButtons($s->id . '_all', '', $name . ', ' . sprintf($this->txt('cb_excuse_for_all'), $open)) : '') . '</th>'
            . '<th class="xsa-cb-reason">' . ($open > 1 ? '<input type="text" class="form-control xsa-cb-note" maxlength="' . BookRepository::TEXT_LENGTH . '" autocomplete="off" aria-label="' . $this->e($name . ', ' . sprintf($this->txt('cb_excuse_for_all'), $open) . ', ' . $this->txt('cb_col_note')) . '">' : '') . '</th></tr>';
        return '<tbody>' . $head . $rows . '</tbody>';
    }

    /** E, A and U beside each other. The page posts only what was changed, hence no use of the names. */
    private function excuseButtons(string $id, string $chosen, string $label): string
    {
        $html = '';
        foreach (Marks::CLEARED as $mark) {
            $meaning = $this->e($this->txt('cb_mark_' . strtolower($mark)));
            $html .= '<label title="' . $meaning . '"><input type="radio" class="xsa-cb-excuse" name="cb_x_' . $this->e($id) . '" value="' . $mark . '"' . ($mark === $chosen ? ' checked' : '') . ' autocomplete="off" aria-label="' . $this->e(Marks::show($mark)) . ' ' . $meaning . '"><span>' . $this->e(Marks::show($mark)) . '</span></label>';
        }
        return '<span class="xsa-cb-marks" role="radiogroup" aria-label="' . $this->e($label) . '">' . $html . '</span>';
    }

    /** What was missed that day: "F ganzer Tag" or the hours per mark. */
    private function missed(array $d): string
    {
        if ($d['whole'] && $d['mark'] !== '') {
            return '<div><span class="xsa-cb-chip" data-mark="' . $d['mark'] . '">' . $this->e(Marks::show($d['mark'])) . '</span> ' . $this->e($this->txt('cb_whole_day')) . '</div>';
        }
        $groups = [];
        foreach ($d['blocks'] as $block => $m) {
            $groups[Marks::text($m['mark'], $m['minutes'])][] = Blocks::label((string) $block);
        }
        $html = '';
        foreach ($groups as $text => $labels) {
            $html .= '<div><span class="xsa-cb-chip" data-mark="' . $text[0] . '">' . $this->e(Marks::show($text)) . '</span> ' . $this->e(implode(', ', $labels)) . '</div>';
        }
        return $html;
    }

    /** Stores the days changed on the page and answers with them as they are now. */
    private function excuseAuto(): never
    {
        $body = $this->body()[self::F_EXCUSE] ?? null;
        $known = [];
        foreach ([...$this->editor()->students(), ...$this->editor()->archivedStudents()] as $s) {
            $known[$s->id] = true;
        }
        $answer = ['error' => null, 'time' => date('H:i'), 'days' => []];
        foreach (is_array($body) ? $body : [] as $id => $days) {
            foreach (is_array($days) ? $days : [] as $day => $set) {
                $day = (string) $day;
                if (!isset($known[$id]) || !Plan::isDate($day) || !is_array($set)) {
                    continue;
                }
                $mark = isset($set['mark']) ? Marks::clean(self::string($set['mark'])) : null;
                $marks = $this->repo->marks($this->entryId, $day, $day);
                $lateOnly = Absences::days($marks)[$id][$day]['late'] ?? false;
                foreach ($marks[$day] ?? [] as $block => $students) {
                    $m = $students[$id] ?? null;
                    $late = $m !== null && $m['mark'] === Marks::LATE;
                    if ($m === null || !$late && !Marks::isAbsent($m['mark'])) {
                        continue;
                    }
                    $new = $m;
                    if ($mark !== null) {
                        $cleared = in_array($mark, Marks::CLEARED, true);
                        $new[$late ? 'excuse' : 'mark'] = $cleared ? $mark : ($late ? '' : Marks::OPEN);
                    }
                    if (isset($set['note']) && $late === $lateOnly) {
                        $new['note'] = mb_substr(self::string($set['note']), 0, BookRepository::TEXT_LENGTH);
                    }
                    if ($new !== $m) {
                        $this->repo->saveMark($this->entryId, $day, (string) $block, (int) $id, $new['mark'], $new['minutes'], $new['note'], $this->userId, $new['excuse']);
                        $this->logMark($day, (string) $block, (int) $id, $m, $new);
                    }
                }
                $now = Absences::days($this->repo->marks($this->entryId, $day, $day))[$id][$day] ?? null;
                if ($now === null) {
                    $answer['error'] = 'cb_excuse_gone';
                    continue;
                }
                $answer['days'][$id][$day] = ['mark' => $now['choice'], 'note' => $now['note'], 'missed' => $this->missed($now)];
            }
        }
        $answer['days'] = (object) $answer['days'];
        foreach ([...$this->editor()->students(), ...$this->editor()->archivedStudents()] as $s) {
            if ($s->id === (int) $this->query(self::P_STUDENT)) {
                $answer['summary'] = $this->studentSummary($s, $this->repo->marks($this->entryId, '0000-00-00', '9999-12-31'));
            }
        }
        $this->answer($answer);
    }

    // ---------------------------------------------------------------------
    // Statistik
    // ---------------------------------------------------------------------

    private function statistics(): string
    {
        $plan = $this->repo->plan($this->entryId);
        if ($plan->periods === []) {
            return $this->withoutDays($plan);
        }
        $asked = $this->query(self::P_PERIOD);
        $asked = ctype_digit($asked) && isset($plan->periods[(int) $asked]) ? (int) $asked : null;
        $period = $asked === null ? null : $plan->periods[$asked];
        $absentFirst = $this->query(self::P_SORT) === 'absent';
        $marks = $this->repo->marks($this->entryId, $period['from'] ?? (string) $plan->first(), $period['to'] ?? (string) $plan->last());
        $closed = $this->repo->closed($this->entryId, $period['from'] ?? (string) $plan->first(), $period['to'] ?? (string) $plan->last());
        $byStudent = Statistics::ofStudents($marks, $closed, $this->repo->lessons($this->entryId, $period['from'] ?? (string) $plan->first(), $period['to'] ?? (string) $plan->last()));
        $days = [];
        foreach ($byStudent as $own) {
            $days += array_flip(array_column(array_filter($own, static fn(array $m): bool => Marks::counts($m['mark'])), 'day'));
        }
        $list = [];
        foreach ($this->studentsOf($byStudent) as $s) {
            $own = array_filter(array_column($byStudent[$s->id] ?? [], 'mark'), static fn(string $mark): bool => $mark !== '');
            if ($own === [] || array_filter($own, Marks::counts(...)) !== []) { // else always ignored
                $list[] = [$s, Statistics::count($byStudent[$s->id] ?? [])];
            }
        }
        if ($absentFirst) {
            usort($list, static fn(array $a, array $b): int => [Statistics::absent($b[1]), $b[1]['partly']] <=> [Statistics::absent($a[1]), $a[1]['partly']]);
        }
        $rows = '';
        foreach ($list as [$s, $counts]) {
            $striking = '';
            foreach (Patterns::find($byStudent[$s->id] ?? []) as $p) {
                $striking .= '<div title="' . $this->e($this->texts->pattern($p, true)) . '">' . $this->e($this->texts->pattern($p, false)) . '</div>';
            }
            $rows .= '<tr><th scope="row">' . $this->nameLink($s) . '</th><td class="xsa-cb-share">' . $this->share($counts) . '</td>';
            foreach ([$counts['x'], $counts['partly'], Statistics::absent($counts)] as $number) {
                $rows .= '<td>' . ($number > 0 ? $number : '–') . '</td>';
            }
            foreach (Statistics::ABSENT as $i => $mark) {
                $rows .= '<td' . ($i === 0 ? ' class="xsa-cb-first"' : '') . '>' . ($counts[$mark] > 0 ? '<span class="xsa-cb-chip" data-mark="' . $mark . '">' . $counts[$mark] . '</span>' : '') . '</td>';
            }
            $rows .= '<td class="xsa-cb-first">' . ($counts['V'] > 0 ? '<span class="xsa-cb-chip" data-mark="V">' . $counts['V'] . '</span>' : '') . '</td>'
                . '<td>' . ($counts['minutes'] > 0 ? $counts['minutes'] : '') . '</td><td class="xsa-cb-first xsa-cb-striking">' . $striking . '</td></tr>';
        }
        $marked = '';
        foreach (Statistics::ABSENT as $i => $mark) {
            $marked .= '<th' . ($i === 0 ? ' class="xsa-cb-first"' : '') . '><abbr title="' . $this->e($this->txt('cb_mark_' . strtolower($mark))) . '">' . $this->e(Marks::show($mark)) . '</abbr></th>';
        }

        $periods = '';
        if (count($plan->periods) > 1) {
            foreach ([null, ...array_keys($plan->periods)] as $i) {
                $label = $i === null ? $this->txt('cb_all_periods') : self::date($plan->periods[$i]['from']) . ' – ' . self::date($plan->periods[$i]['to']);
                $periods .= $this->choice($label, $i, $absentFirst, $i === $asked);
            }
            $periods = '<nav class="xsa-cb-blocks" aria-label="' . $this->e($this->txt('cb_periods')) . '">' . $periods . '</nav>';
        }
        return Intro::html($this->plugin, 'cb_stats_info') . $this->openHours()
            . '<div class="xsa-cb-nav xsa-cb-head"><strong>' . $this->e(sprintf($this->txt('cb_days_entered'), count($days))) . '</strong>'
            . '<nav class="xsa-cb-sort" aria-label="' . $this->e($this->txt('cb_sort')) . '">'
            . $this->choice($this->txt('cb_sort_name'), $asked, false, !$absentFirst) . $this->choice($this->txt('cb_sort_absent'), $asked, true, $absentFirst) . '</nav></div>'
            . $periods . '<div class="xsa-cb-bar">' . $this->legend(array_values(array_diff(Marks::ALL, [Marks::IGNORED]))) . '</div>'
            . '<div class="xsa-cb-scroll xsa-cb-sheet"><table class="xsa-cb-table xsa-cb-matrix xsa-cb-stats"><thead><tr><th rowspan="2">' . $this->e($this->txt('sbm_col_student')) . '</th>'
            . '<th colspan="4">' . $this->e($this->txt('cb_stat_days')) . '</th><th colspan="4" class="xsa-cb-first">' . $this->e($this->txt('cb_stat_reason')) . '</th>'
            . '<th colspan="2" class="xsa-cb-first">' . $this->e($this->txt('cb_mark_v')) . '</th><th rowspan="2" class="xsa-cb-first xsa-cb-striking">' . $this->e($this->txt('cb_striking')) . '</th></tr><tr><th class="xsa-cb-share"></th>'
            . '<th>' . $this->e($this->txt('cb_stat_x')) . '</th><th>' . $this->e($this->txt('cb_stat_partly')) . '</th><th>' . $this->e($this->txt('cb_stat_absent')) . '</th>' . $marked
            . '<th class="xsa-cb-first">' . $this->e($this->txt('cb_stat_v')) . '</th><th>' . $this->e($this->txt('cb_stat_minutes')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /** One choice above the statistics: period and order stay together. */
    private function choice(string $label, ?int $period, bool $absentFirst, bool $active): string
    {
        $this->ctrl->setParameter($this->gui, self::P_PERIOD, $period);
        $this->ctrl->setParameter($this->gui, self::P_SORT, $absentFirst ? 'absent' : null);
        $link = $this->ctrl->getLinkTarget($this->gui, 'cbStats');
        $this->ctrl->setParameter($this->gui, self::P_PERIOD, null);
        $this->ctrl->setParameter($this->gui, self::P_SORT, null);
        return '<a href="' . $this->e($link) . '" class="xsa-cb-block' . ($active ? ' xsa-cb-active" aria-current="true' : '') . '">' . $this->e($label) . '</a>';
    }

    /** The days of one student as a bar in the colours of the marks. The numbers stand beside it. @param array<string, int> $counts */
    private function share(array $counts): string
    {
        $html = '';
        foreach ([Marks::PRESENT, 'partly', ...Statistics::ABSENT] as $kind) {
            if ($counts[$kind] > 0) {
                $html .= '<span data-mark="' . $kind . '" style="flex-grow:' . $counts[$kind] . '"></span>';
            }
        }
        return '<div aria-hidden="true">' . $html . '</div>';
    }

    /** Hours begun but not closed do not count: named with links to them. */
    private function openHours(): string
    {
        $open = $this->repo->openHours($this->entryId, Plan::add(date('Y-m-d'), 1));
        if ($open === []) {
            return '';
        }
        $links = [];
        foreach (array_slice($open, 0, 10) as [$day, $block]) {
            $links[] = $this->ui->link()->standard(self::date($day, 'd.m.') . ' ' . Blocks::label($block), $this->link('cbShow', $day, $block));
        }
        return $this->render($this->ui->messageBox()->info(sprintf($this->txt('cb_stats_open'), count($open)))->withLinks($links));
    }

    // ---------------------------------------------------------------------
    // Einrichten
    // ---------------------------------------------------------------------

    /** @param array{periods: list<array{from: string, to: string}>, weekdays: list<int>, mode: string}|null $values refused input to show again */
    private function setup(?array $values = null): string
    {
        $settings = $this->repo->settings($this->entryId);
        $values ??= ['periods' => $this->repo->periods($this->entryId), 'weekdays' => $settings['weekdays'], 'mode' => $settings['mode'], 'share' => (new ShareRepository($this->dic->database()))->isOn($this->entryId)];
        $periods = $values['periods'] !== [] ? $values['periods'] : [['from' => '', 'to' => '']];
        $row = fn(string $from, string $to): string => '<div class="xsa-cb-period"><input type="date" class="form-control" name="cb_from[]" value="' . $this->e($from) . '" aria-label="' . $this->e($this->txt('cb_from')) . '">'
            . '<span>' . $this->e($this->txt('cb_to')) . '</span><input type="date" class="form-control" name="cb_to[]" value="' . $this->e($to) . '" aria-label="' . $this->e($this->txt('cb_to_long')) . '">'
            . '<button type="button" class="btn btn-default xsa-cb-remove" aria-label="' . $this->e($this->txt('cb_period_remove')) . '" title="' . $this->e($this->txt('cb_period_remove')) . '">–</button></div>';
        $days = '';
        for ($d = 1; $d <= 7; $d++) {
            $days .= '<label><input type="checkbox" name="cb_weekday[]" value="' . $d . '"' . (in_array($d, $values['weekdays'], true) ? ' checked' : '') . '> ' . $this->e($this->txt('cb_day_' . $d)) . '</label>';
        }
        $modes = '';
        foreach ([BookRepository::MODE_SELECT, BookRepository::MODE_TAP] as $mode) {
            $modes .= '<label><input type="radio" name="cb_mode" value="' . $mode . '"' . ($values['mode'] === $mode ? ' checked' : '') . '> ' . $this->e(sprintf($this->txt('cb_mode_' . $mode), implode(', ', array_map(Marks::show(...), Marks::ALL)))) . '</label>';
        }
        $html = '<form method="post" action="' . $this->e($this->ctrl->getFormAction($this->gui, 'cbSetupSave')) . '" class="xsa-cb-setup">'
            . '<fieldset><legend>' . $this->e($this->txt('cb_periods_label')) . '</legend><div class="xsa-cb-periods">'
            . implode('', array_map(static fn(array $p): string => $row($p['from'], $p['to']), $periods)) . '</div>'
            . '<template>' . $row('', '') . '</template>'
            . '<button type="button" class="btn btn-default xsa-cb-add">' . $this->e($this->txt('cb_period_add')) . '</button></fieldset>'
            . '<fieldset class="xsa-cb-weekdays"><legend>' . $this->e($this->txt('cb_weekdays')) . '</legend>' . $days . '</fieldset>'
            . '<fieldset class="xsa-cb-modes"><legend>' . $this->e($this->txt('cb_mode')) . '</legend>' . $modes . '</fieldset>'
            . '<fieldset><legend>' . $this->e($this->txt('cb_legend')) . '</legend>' . $this->legend(Marks::ALL) . '</fieldset>'
            . ($this->mayTell() ? '<fieldset class="xsa-cb-modes"><legend>' . $this->e($this->txt('cb_share_label')) . '</legend><label><input type="checkbox" name="cb_share" value="1"' . ($values['share'] ? ' checked' : '') . '> '
                . $this->e($this->txt('cb_share_on')) . '</label>' . ((new ClassShare($this->dic->database(), $this->plugin))->lacksNews($this->gui->getEntry()->objId) ? '<p>' . $this->newsOff() . '</p>' : '') . '</fieldset>' : '')
            . '<button type="submit" class="btn btn-primary" name="cmd[cbSetupSave]">' . $this->e($this->dic->language()->txt('save')) . '</button></form>';
        return ($this->repo->periods($this->entryId) !== [] ? TimetableGui::views($this->ctrl, $this->gui, $this->plugin, 'cbSetup') : '') . Intro::html($this->plugin, 'cb_setup_info')
            . $this->render($this->ui->panel()->standard($this->txt('sbm_tab_setup'), $this->ui->legacy($html))) . $this->retentionNote();
    }

    private function mayTell(): bool
    {
        return (new ClassShare($this->dic->database(), $this->plugin))->isPossible($this->gui->getEntry()->objId);
    }

    /** When the class book will be deleted, if the administration has it switched on. */
    private function retentionNote(): string
    {
        $settings = new ClassBookSettings();
        $books = (new BookRepository($this->dic->database()))->lastDays()[$this->gui->getEntry()->objId] ?? [];
        if (!$settings->keepOn() || $books === []) {
            return '';
        }
        return '<p>' . $this->e(sprintf($this->txt('cb_deleted_on'), self::date(ClassBookRetention::dueOn(max($books), $settings->keepDays())))) . '</p>';
    }

    private function saveSetup(): string
    {
        $body = $this->body();
        $from = is_array($body['cb_from'] ?? null) ? array_values($body['cb_from']) : [];
        $to = is_array($body['cb_to'] ?? null) ? array_values($body['cb_to']) : [];
        $weekdays = array_values(array_unique(array_filter(
            array_map('intval', is_array($body['cb_weekday'] ?? null) ? $body['cb_weekday'] : []),
            static fn(int $d): bool => $d >= 1 && $d <= 7
        )));
        sort($weekdays);
        $values = ['periods' => [], 'weekdays' => $weekdays, 'mode' => self::string($body['cb_mode'] ?? null), 'share' => isset($body['cb_share'])];
        $error = null;
        foreach ($from as $i => $f) {
            $p = ['from' => self::string($f), 'to' => self::string($to[$i] ?? null)];
            if ($p['from'] === '' && $p['to'] === '') {
                continue;
            }
            $values['periods'][] = $p;
            if (!Plan::isDate($p['from']) || !Plan::isDate($p['to'])) {
                $error ??= $this->txt('cb_err_dates');
            } elseif ($p['from'] > $p['to']) {
                $error ??= $this->txt('cb_err_order');
            } elseif (Plan::add($p['from'], 731) < $p['to']) {
                $error ??= $this->txt('cb_err_long');
            }
        }
        if ($values['periods'] === []) {
            $error ??= $this->txt('cb_err_none');
        }
        if ($weekdays === []) {
            $error ??= $this->txt('cb_err_weekdays');
        }
        if ($error === null) {
            // days with entries never disappear by accident
            $lost = (new Plan($values['periods'], $weekdays, $this->repo->usedDays($this->entryId)))->uncovered();
            if ($lost !== []) {
                $error = sprintf($this->txt('cb_err_used'), self::date(min($lost)), self::date(max($lost)));
            }
        }
        if ($error !== null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $error);
            return $this->setup($values);
        }
        $new = $this->repo->periods($this->entryId) === [];
        usort($values['periods'], static fn(array $a, array $b): int => $a <=> $b);
        $this->repo->saveSettings($this->entryId, $values['mode'], $weekdays);
        $this->repo->savePeriods($this->entryId, $values['periods']);
        if ($this->mayTell()) {
            (new ShareRepository($this->dic->database()))->saveOn($this->entryId, $values['share']);
        }
        $this->message('success', $this->txt('sbm_setup_saved'));
        $this->redirect($new ? 'cbShow' : 'cbSetup');
    }
}
