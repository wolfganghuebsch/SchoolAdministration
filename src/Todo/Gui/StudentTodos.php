<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo\Gui;

use ILIAS\UI\Component\Symbol\Icon\Standard;
use SchoolAdministration\Modules\ClassBook\Gui\Material;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;
use SchoolAdministration\Modules\ClassBook\Share\TaskButton;
use SchoolAdministration\Modules\TrainerConsultationDay\Gui\GuestDayPage;
use SchoolAdministration\School\Gui\PollsTab;
use SchoolAdministration\School\OpenWork;
use SchoolAdministration\Todo\OwnTodos;
use SchoolAdministration\Todo\PersonTodos;
use SchoolAdministration\Todo\TeacherWork;
use SchoolAdministration\Todo\Todo;

/**
 * What the person logged in has to do: open, below it done. One tap ticks off,
 * a second one takes it back. For teachers (tab "Zu erledigen") also what is
 * open in their classes; a tap on such a row leads there.
 */
final class StudentTodos
{
    private const F_DONE = 'todo_done';
    private const F_UNDO = 'todo_undo';
    /** In front of the number of a to-do for one person; without it the number is an assignment */
    private const PERSON = 'p';
    private const TICK = 'tick';
    public const COMMANDS = ['show', self::TICK];

    private \ILIAS\DI\Container $dic;
    private int $userId;

    public function __construct(private readonly \ilSchoolAdministrationTodoGUI $gui, private readonly \ilPlugin $plugin, private readonly bool $teacher = false)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->userId = (int) $DIC->user()->getId();
    }

    public function execute(string $cmd): string
    {
        if ($cmd === self::TICK) {
            $this->tick();
        }
        $db = $this->dic->database();
        $items = $this->teacher ? TeacherWork::forUser($db, $this->plugin, $this->userId) : OwnTodos::forUser($db, $this->userId);
        $open = array_filter($items, static fn(array $i): bool => !$i['done']);
        $done = array_filter($items, static fn(array $i): bool => $i['done']);
        $html = $this->box('todo_open', $open)
            . ($done !== [] ? $this->box('todo_done', $done) : '');
        return '<form method="post" action="' . htmlspecialchars($this->dic->ctrl()->getFormAction($this->gui, self::TICK), ENT_QUOTES) . '">'
            . '<input type="hidden" name="cmd[' . self::TICK . ']" value="1">' . $html . '</form>';
    }

    /** @param array<int, array<string, mixed>> $items */
    private function box(string $title, array $items): string
    {
        $rows = implode('', array_map($this->row(...), $items));
        return '<section><h2>' . Todo::e($this->plugin->txt($title)) . '</h2>'
            . ($rows !== '' ? '<ul>' . $rows . '</ul>' : '<p class="xsa-todo-none">' . Todo::e($this->plugin->txt($this->teacher ? 'ov_todo_none' : 'cm_none')) . '</p>') . '</section>';
    }

    /** @param array<string, mixed> $i see OwnTodos */
    private function row(array $i): string
    {
        if ($i['kind'] === 'work') {
            return $this->work($i);
        }
        $title = Todo::e($i['title']);
        if ($i['kind'] === 'task') {
            $title = '<a href="' . htmlspecialchars($this->dic->exercise()->internal()->gui()->permanentLink()->getPermanentLink($i['exc'], $i['id']), ENT_QUOTES) . '">' . $title . '</a>';
        } elseif ($i['kind'] === 'page' && $i['url'] !== '') {
            $title = '<a href="' . htmlspecialchars($i['url'], ENT_QUOTES) . '">' . $title . '</a>';
        }
        $by = match ($i['by']) {
            'book' => $this->plugin->txt('todo_by_book'),
            'matter' => $this->plugin->txt('todo_by_matter'),
            'page' => $i['done'] ? '' : $this->plugin->txt('todo_by_page'),
            '' => $i['done'] ? '' : $this->plugin->txt('todo_by_exercise'),
            default => sprintf($this->plugin->txt($i['kind'] === 'person' ? 'todo_from_person' : 'todo_from'), $i['by']),
        };
        $about = array_filter([$i['from'], $by, $i['missing'] !== [] ? $this->plugin->txt('cm_missing') . ': ' . implode(', ', $i['missing']) : '']);
        return '<li' . ($i['done'] ? ' class="is-done"' : '') . '>' . $this->check($i)
            . '<div class="xsa-todo-what"><b>' . $title . '</b><small>' . Todo::e(implode(' · ', $about)) . '</small></div>'
            . $this->open($i) . self::date($i['due'], $i['late'], $i['done'], $this->plugin) . '</li>';
    }

    /** Something open in a class: done there, never ticked here. */
    private function work(array $i): string
    {
        $step = $i['step'];
        // the core icon of tasks is a ticked box: in this list it would say "done"
        $icon = $this->dic->ui()->renderer()->render($this->dic->ui()->factory()->symbol()->icon()->standard($step['icon'] === Standard::TASK ? Standard::GRP : $step['icon'], '', 'medium'));
        $day = $i['due'] === '' ? '' : date('d.m.Y', (int) strtotime($i['due']));
        $due = $step['until'] || $day === ''
            ? self::date($i['due'], $i['late'], false, $this->plugin)
            : '<span class="xsa-todo-due' . (self::isSoon($i['due']) ? ' is-soon' : '') . '">' . Todo::e($day) . '</span>';
        return '<li class="is-link"><span class="xsa-todo-icon">' . $icon . '</span><div class="xsa-todo-what"><b><a href="'
            . htmlspecialchars($this->workLink($step['kind'], $step['id'], $i['ref']), ENT_QUOTES) . '">' . Todo::e($i['title']) . '</a></b><small>'
            . Todo::e($i['from'] . ' · ' . $step['detail']) . '</small></div>' . $due . '<span class="xsa-todo-go" aria-hidden="true">›</span></li>';
    }

    private function workLink(string $kind, int $id, int $refId): string
    {
        $ctrl = $this->dic->ctrl();
        $object = \ilObjSchoolAdministrationGUI::class;
        [$class, $cmd, $param] = match ($kind) {
            OpenWork::ENTRY => [\ilSchoolAdministrationEntryGUI::class, 'showEntry', \ilSchoolAdministrationEntryGUI::PARAM_ENTRY],
            OpenWork::POLL => [\ilSchoolAdministrationManageGUI::class, 'polls_view', PollsTab::PARAM],
            OpenWork::ACCOUNTS => [\ilSchoolAdministrationManageGUI::class, 'accounts_show', ''],
            OpenWork::DAY => [$object, 'guestDay', GuestDayPage::PARAM_DAY],
            default => [$object, 'showOverview', ''],
        };
        $ctrl->setParameterByClass($object, 'ref_id', $refId);
        if ($param !== '') {
            $ctrl->setParameterByClass($class, $param, $id);
        }
        $link = $ctrl->getLinkTargetByClass(array_values(array_unique([\ilObjPluginDispatchGUI::class, $object, $class])), $cmd);
        $ctrl->clearParametersByClass($class);
        $ctrl->clearParametersByClass($object);
        return $link;
    }

    private static function isSoon(string $due): bool
    {
        return $due !== '' && $due <= date('Y-m-d', strtotime('+2 days'));
    }

    /** A button to tick, or only the box where somebody else ticks. */
    private function check(array $i): string
    {
        $mark = $i['done'] ? '<span aria-hidden="true">✓</span>' : '';
        if (!$i['tick'] || $i['kind'] === 'task' && $i['done'] && !$this->isTicked($i['id'])) {
            return '<span class="xsa-todo-check is-fixed">' . $mark . '</span>';
        }
        $label = sprintf($this->plugin->txt($i['done'] ? 'todo_untick_label' : 'todo_tick_label'), $i['title']);
        return '<button type="submit" class="xsa-todo-check" name="' . ($i['done'] ? self::F_UNDO : self::F_DONE) . '" value="' . ($i['kind'] === 'person' ? self::PERSON : '') . $i['id'] . '" title="'
            . Todo::e($label) . '" aria-label="' . Todo::e($label) . '">' . $mark . '</button>';
    }

    /** What there is to open, only if the student may. */
    private function open(array $i): string
    {
        if ($i['sheet']) {
            $gui = \ilSchoolAdministrationClassMattersGUI::class;
            $this->dic->ctrl()->setParameterByClass($gui, \ilSchoolAdministrationClassMattersGUI::PARAM, $i['id']);
            $url = $this->dic->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, $gui], 'file');
            $this->dic->ctrl()->clearParametersByClass($gui);
            return $this->link($url, $this->plugin->txt('todo_sheet'));
        }
        if ($i['kind'] === 'page') {
            return $i['done'] || $i['url'] === '' ? '' : $this->link($i['url'], $this->plugin->txt('todo_open_page'));
        }
        if ($i['kind'] === 'task' && !$i['tick']) {
            return $i['done'] ? '' : $this->link($this->dic->exercise()->internal()->gui()->permanentLink()->getPermanentLink($i['exc'], $i['id']), $this->plugin->txt('todo_open_exercise'));
        }
        if ($i['ref'] === 0 || !Material::alive($i['ref'], $i['sub']) || !$this->dic->access()->checkAccess('read', '', $i['ref'])) {
            return '';
        }
        return $this->link(Material::url($i['ref'], $i['sub']), $i['sub'] > 0 ? (string) Material::pageTitle($i['ref'], $i['sub']) : Material::currentTitle($i['ref'], 0));
    }

    private function link(string $url, string $text): string
    {
        return '<a class="btn btn-default" href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . Todo::e($text) . '</a>';
    }

    public static function date(string $due, bool $late, bool $done, \ilPlugin $plugin): string
    {
        $soon = !$done && self::isSoon($due);
        return '<span class="xsa-todo-due' . ($soon ? ' is-soon' : '') . '">'
            . ($due === '' ? '' : Todo::e(sprintf($plugin->txt('cb_exc_due'), date('d.m.Y', (int) strtotime($due))) . ($late ? ', ' . $plugin->txt('cm_overdue') : ''))) . '</span>';
    }

    /** Done by the tick, not by a text of the student: taking it back would delete that. */
    private function isTicked(int $assId): bool
    {
        $db = $this->dic->database();
        $row = $db->fetchAssoc($db->queryF('SELECT atext FROM exc_returned WHERE ass_id = %s AND user_id = %s', ['integer', 'integer'], [$assId, $this->userId]));
        // the word in the language the student had when ticking
        return in_array(trim((string) ($row['atext'] ?? '')), [$this->plugin->txt('cb_task_done'), 'Erledigt', 'Done'], true);
    }

    /** Only one of the own ones in the list. */
    private function tickPersonal(int $id, bool $done): never
    {
        foreach (OwnTodos::forUser($this->dic->database(), $this->userId) as $i) {
            if ($i['kind'] === 'person' && $i['id'] === $id) {
                (new PersonTodos($this->dic->database(), $this->plugin))->tick($id, $this->userId, $done);
                $this->dic->ctrl()->redirect($this->gui, 'show');
            }
        }
        $this->gui->back('failure', $this->plugin->txt('cb_task_closed'));
    }

    private function tick(): never
    {
        $post = $this->dic->http()->wrapper()->post();
        $sent = fn(string $name): string => $post->has($name) ? $post->retrieve($name, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->string(), $this->dic->refinery()->always('')])) : '';
        $done = $sent(self::F_DONE) !== '';
        $value = $sent($done ? self::F_DONE : self::F_UNDO);
        $id = (int) ltrim($value, self::PERSON);
        if (str_starts_with($value, self::PERSON)) {
            $this->tickPersonal($id, $done);
        }
        $item = null;
        foreach (OwnTodos::forUser($this->dic->database(), $this->userId) as $i) {
            $item = $i['kind'] === 'task' && $i['id'] === $id && $i['tick'] ? $i : $item;
        }
        $submission = $item !== null && ExerciseTask::alive($item['exc'], $id) ? TaskButton::submission($id, true) : null;
        if ($submission === null) {
            $this->gui->back('failure', $this->plugin->txt('cb_task_closed'));
        }
        if ($done && !$submission->hasSubmitted()) {
            $submission->updateTextSubmission($this->plugin->txt('cb_task_done'));
        } elseif (!$done && $this->isTicked($id)) {
            $submission->updateTextSubmission('');
        }
        $this->dic->ctrl()->redirect($this->gui, 'show');
        exit;
    }
}
