<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo\Gui;

use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Modules\ClassBook\Gui\Material;
use SchoolAdministration\Modules\ClassBook\Gui\MaterialGui;
use SchoolAdministration\Modules\ClassBook\Gui\OpenedInIlias;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;
use SchoolAdministration\Todo\GroupExercise;
use SchoolAdministration\Todo\OwnTodos;
use SchoolAdministration\Todo\PageTodos;
use SchoolAdministration\Todo\PersonTodos;
use SchoolAdministration\Todo\Todo;
use SchoolAdministration\Todo\TodoGroups;
use SchoolAdministration\Todo\TodoMailer;
use SchoolAdministration\Todo\TodoRepository;
use SchoolAdministration\Todo\TodoService;

/**
 * The tab "Aufgegeben" of a teacher: a new to-do, below it the ones given. What was opened
 * in ILIAS last stands first in "Dazu öffnen", also single pages of learning
 * modules (user message 2026-12-29).
 */
final class TeacherTodos
{
    /** The tab "Aufgegeben" */
    public const SHOW = 'given';
    /** Pages with a way back instead of the tabs */
    public const INNER = ['edit', 'update', 'confirmDelete'];
    /** Names suggested while typing */
    public const NAMES = 'names';
    private const P_ID = 'todo_id';
    private const P_ALL = 'todo_all';
    /** Values of "Dazu öffnen" besides "ref:page:assignment" */
    private const TREE = 'tree';
    /** Tree "other group or course" */
    private const MORE = 'todo_more_groups';
    /** People, by login */
    private const PEOPLE = 'todo_people';
    private const MAIL = 'todo_mail';
    /** Mail when it is given, and the day before */
    private const NOW = 'now';
    private const REMIND = 'remind';
    private const NONE = 'none';
    /** Page and groups the teacher was told about: they have it with its exercises already */
    private const TWICE = 'todo_twice';
    private const RECENT_MAX = 8;
    /** Assignments of one exercise, else they fill the whole list */
    private const TASKS_MAX = 3;

    private \ILIAS\DI\Container $dic;
    private int $userId;
    private TodoRepository $repo;
    private TodoService $service;
    private TodoGroups $groups;
    /** @var array<string, array{ref: int, ass: int, title: string, due: string, exercise: string, offline: bool}> value of the choice => assignment */
    private array $tasks = [];

    public function __construct(private readonly \ilSchoolAdministrationTodoGUI $gui, private readonly \ilPlugin $plugin)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->userId = (int) $DIC->user()->getId();
        $this->repo = new TodoRepository($DIC->database());
        $this->service = new TodoService($DIC->database(), $plugin);
        $this->groups = new TodoGroups($DIC->database(), $this->userId);
    }

    /** Only the trees, for their async requests. */
    public function pickerForm(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->addItem($this->picker($form));
        $form->addItem($this->groupPicker($form));
        return $form;
    }

    public function execute(string $cmd): string
    {
        return match ($cmd) {
            'give' => $this->give(),
            'edit' => $this->editPage($this->form($this->todo())),
            'update' => $this->update(),
            'confirmDelete' => $this->confirmDelete(),
            'delete' => $this->delete(),
            default => $this->page($this->form(null)),
        };
    }

    // ---------------------------------------------------------------------
    // Pages
    // ---------------------------------------------------------------------

    private function page(\ilPropertyFormGUI $form): string
    {
        // the core form knows no primary button
        $html = str_replace('class="btn btn-default" type="submit" name="cmd[give]"', 'class="btn btn-primary" type="submit" name="cmd[give]"', $form->getHTML());
        return $html . $this->given();
    }

    private function editPage(\ilPropertyFormGUI $form): string
    {
        $this->dic->tabs()->setBackTarget($this->dic->language()->txt('back'), $this->dic->ctrl()->getLinkTarget($this->gui, self::SHOW));
        return $form->getHTML();
    }

    private function number(string $name): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has($name) ? $query->retrieve($name, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->int(), $this->dic->refinery()->always(0)])) : 0;
    }

    /** The to-do of the link, only if this person may change it. */
    private function todo(): Todo
    {
        $todo = $this->repo->get($this->number(self::P_ID));
        if ($todo === null || !$this->mayChange($todo)) {
            $this->gui->back('failure', $this->plugin->txt('todo_gone'), self::SHOW);
        }
        $this->dic->ctrl()->setParameter($this->gui, self::P_ID, $todo->id);
        return $todo;
    }

    /** The to-dos this person may change: the own ones, as class teacher all of the class. */
    private function given(): string
    {
        $todos = [];
        $led = array_values(array_filter($this->groups->own(), $this->groups->isLead(...)));
        foreach ([...$this->repo->byGiver($this->userId), ...$this->repo->ofGroups($led)] as $todo) {
            if ($todo->usrId > 0 || GroupStaff::isGroup($todo->group)) {
                $todos[$todo->id] = $todo;
            }
        }
        $todos = array_values($todos);
        $tasks = $this->service->tasks($todos);
        // with the learning pages of the other plugin in one list, by date
        $list = array_map(static fn(Todo $t): array => [$tasks[$t->assId]['due'] ?? $t->due, $t->id, $t], $todos);
        foreach (PageTodos::givenBy($this->userId, $this->dic->ctrl()->getLinkTarget($this->gui, self::SHOW)) as $n => $page) {
            $list[] = [$page['due'], $n, $page];
        }
        usort($list, static fn(array $a, array $b): int => [$a[0] === '', $a[0], $a[1]] <=> [$b[0] === '', $b[0], $b[1]]);
        $from = date('Y-m-d', strtotime('-' . OwnTodos::DAYS . ' days'));
        $all = $this->number(self::P_ALL) === 1;
        $rows = '';
        $older = 0;
        foreach ($list as [$due, , $todo]) {
            if (!$all && $due !== '' && $due < $from) {
                $older++;
                continue;
            }
            $rows .= $todo instanceof Todo ? $this->row($todo, $tasks[$todo->assId] ?? null) : $this->pageRow($todo);
        }
        $more = '';
        if ($older > 0) {
            $this->dic->ctrl()->setParameter($this->gui, self::P_ALL, 1);
            $more = '<p><a href="' . htmlspecialchars($this->dic->ctrl()->getLinkTarget($this->gui, self::SHOW), ENT_QUOTES) . '">' . Todo::e(sprintf($this->plugin->txt('todo_older'), $older)) . '</a></p>';
            $this->dic->ctrl()->setParameter($this->gui, self::P_ALL, null);
        }
        return '<section><h2>' . Todo::e($this->plugin->txt('todo_given')) . '</h2>'
            . ($rows !== '' ? '<ul>' . $rows . '</ul>' : '<p class="xsa-todo-none">' . Todo::e($this->plugin->txt('todo_given_none')) . '</p>') . $more . '</section>';
    }

    /** The group, or the person. */
    private function for(Todo $todo): string
    {
        return $todo->usrId > 0 ? sprintf($this->plugin->txt('todo_only_for'), PersonTodos::name($todo->usrId)) : $this->groups->title($todo->group);
    }

    /** @param array{exc: int, title: string, due: string}|null $task null: deleted in ILIAS */
    private function row(Todo $todo, ?array $task): string
    {
        $about = [Todo::e($this->for($todo))];
        if ($todo->createdBy !== $this->userId) {
            $about[] = Todo::e(sprintf($this->plugin->txt('todo_from'), \ilObjUser::_lookupFullname($todo->createdBy)));
        }
        if ($todo->refId > 0) {
            $about[] = (new Material($this->plugin))->link(['ref' => $todo->refId, 'sub' => $todo->subId, 'title' => $todo->refTitle]);
        }
        $due = $task['due'] ?? $todo->due;
        $state = '<span class="xsa-todo-state">' . Todo::e($this->plugin->txt('todo_task_gone')) . '</span>';
        if ($todo->usrId > 0) {
            $state = '<span class="xsa-todo-state">' . Todo::e($this->plugin->txt($todo->done > 0 ? 'todo_person_done' : 'todo_person_open')) . '</span>';
        } elseif ($task !== null) {
            ['done' => $done, 'open' => $open] = $this->service->state($todo->assId, $todo->group);
            $count = $done + count($open);
            $text = sprintf($this->plugin->txt('todo_state'), $done, $count);
            $bar = self::bar($done, $count);
            $state = $open === []
                ? '<span class="xsa-todo-state">' . $bar . Todo::e($text) . '</span>'
                : '<details class="xsa-todo-state"><summary>' . $bar . Todo::e($text) . '</summary><p><b>' . Todo::e($this->plugin->txt('todo_still_open')) . '</b> ' . implode('; ', array_map(Todo::e(...), $open)) . '</p></details>';
        }
        $this->dic->ctrl()->setParameter($this->gui, self::P_ID, $todo->id);
        $link = fn(string $cmd, string $text): string => '<a class="btn btn-default" href="' . htmlspecialchars($this->dic->ctrl()->getLinkTarget($this->gui, $cmd), ENT_QUOTES) . '">' . Todo::e($text) . '</a>';
        $buttons = ($todo->own && ($task !== null || $todo->usrId > 0) ? $link('edit', $this->dic->language()->txt('edit')) : '') . $link('confirmDelete', $this->dic->language()->txt('delete'));
        $this->dic->ctrl()->setParameter($this->gui, self::P_ID, null);
        return '<li><div class="xsa-todo-what"><b>' . Todo::e($task['title'] ?? $todo->title) . '</b><small>' . implode(' · ', $about) . '</small></div>'
            . $state . StudentTodos::date($due, false, $due !== '' && $due < date('Y-m-d'), $this->plugin) . '<span class="xsa-todo-actions">' . $buttons . '</span></li>';
    }

    private static function bar(int $done, int $count): string
    {
        return '<span class="xsa-todo-bar" aria-hidden="true"><i style="width:' . ($count > 0 ? (int) round($done / $count * 100) : 0) . '%"></i></span>';
    }

    /** A learning page with its exercises: changed and taken back in the window of its own plugin. */
    private function pageRow(array $page): string
    {
        $about = array_filter([$page['group'] > 0 ? $this->groups->title($page['group']) : '', $this->plugin->txt('todo_page'), $page['closed'] ? $this->plugin->txt('todo_page_closed') : '']);
        $title = Todo::e($page['title']);
        if ($page['url'] !== '') {
            $title = '<a href="' . htmlspecialchars($page['url'], ENT_QUOTES) . '">' . $title . '</a>';
        }
        return '<li><div class="xsa-todo-what"><b>' . $title . '</b><small>' . Todo::e(implode(' · ', $about)) . '</small></div>'
            . '<span class="xsa-todo-state">' . self::bar($page['done'], $page['total']) . Todo::e(sprintf($this->plugin->txt('todo_state'), $page['done'], $page['total'])) . '</span>'
            . StudentTodos::date($page['due'], false, $page['closed'] || $page['due'] !== '' && $page['due'] < date('Y-m-d'), $this->plugin)
            . '<span class="xsa-todo-actions">' . ($page['edit'] !== '' ? '<a class="btn btn-default" href="' . htmlspecialchars($page['edit'], ENT_QUOTES) . '">' . Todo::e($this->dic->language()->txt('edit')) . '</a>' : '') . '</span></li>';
    }

    // ---------------------------------------------------------------------
    // The form
    // ---------------------------------------------------------------------

    /** @param list<int> $first exercises whose assignments stand on top */
    private function form(?Todo $todo, array $first = []): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setShowTopButtons(false);
        $form->setTitle($this->plugin->txt($todo === null ? 'todo_new' : 'todo_edit'));
        if ($todo === null) {
            $form->setDescription($this->plugin->txt('todo_info'));
        }
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, $todo === null ? 'give' : 'update'));

        $title = new \ilTextInputGUI($this->plugin->txt('todo_what'), 'title');
        $title->setMaxLength(Todo::TITLE_MAX);
        $form->addItem($title);
        $due = new \ilDateTimeInputGUI($this->plugin->txt('todo_until'), 'due');
        $form->addItem($due);
        if ($todo === null) {
            foreach ($this->groupChoice($form) as $item) {
                $form->addItem($item);
            }
            $form->addItem($this->peopleField());
        }
        $form->addItem($attach = $this->attachChoice($form, $todo, $first));
        $mail = new \ilCheckboxGroupInputGUI($this->plugin->txt('todo_mail'), self::MAIL);
        if ($todo === null) {
            $mail->addOption(new \ilCheckboxOption($this->plugin->txt('todo_mail_now'), self::NOW));
        }
        $mail->addOption(new \ilCheckboxOption($this->plugin->txt('todo_remind'), self::REMIND));
        $mail->setValue($todo === null ? [self::NOW, self::REMIND] : ($todo->remind ? [self::REMIND] : []));
        $mail->setInfo($this->plugin->txt('todo_remind_info'));
        $form->addItem($mail);
        if ($todo !== null) {
            $title->setValue($todo->title);
            $due->setDate(new \ilDate($todo->due, IL_CAL_DATE));
            $attach->setValue($todo->refId > 0 ? $todo->refId . ':' . $todo->subId . ':0' : self::NONE);
        }
        $form->addCommandButton($todo === null ? 'give' : 'update', $todo === null ? $this->plugin->txt('todo_give') : $this->dic->language()->txt('save'));
        if ($todo !== null) {
            $form->addCommandButton(self::SHOW, $this->dic->language()->txt('cancel'));
        }
        return $form;
    }

    /** Names with suggestions while typing, as when adding members in ILIAS; one line per person. */
    private function peopleField(): \ilTextInputGUI
    {
        $input = new \ilTextInputGUI($this->plugin->txt('todo_for_people'), self::PEOPLE);
        $input->setMulti(true);
        $input->setInfo($this->plugin->txt('todo_for_people_info'));
        $input->setDataSource($this->dic->ctrl()->getLinkTarget($this->gui, self::NAMES, '', true));
        return $input;
    }

    /** The suggestions, in the form the text field of ILIAS expects. */
    public function sendNames(): never
    {
        $query = $this->dic->http()->wrapper()->query();
        $term = $query->has('term') ? $query->retrieve('term', $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->string(), $this->dic->refinery()->always('')])) : '';
        $this->dic->http()->saveResponse($this->dic->http()->response()
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody(\ILIAS\Filesystem\Stream\Streams::ofString((string) json_encode(PersonTodos::suggest($this->dic->database(), $term)))));
        $this->dic->http()->sendResponse();
        $this->dic->http()->close();
    }

    /** @return array{ids: list<int>, unknown: list<string>} */
    private function chosenPeople(): array
    {
        $post = $this->dic->http()->request()->getParsedBody();
        $sent = is_array($post) ? array_filter((array) ($post[self::PEOPLE] ?? []), is_string(...)) : [];
        return PersonTodos::find($this->dic->database(), array_values($sent));
    }

    /** Who gave it, the class teachers and the school management. One for a single person: only who gave it. */
    private function mayChange(Todo $todo): bool
    {
        if ($todo->usrId > 0) {
            return $todo->createdBy === $this->userId;
        }
        return GroupStaff::isGroup($todo->group) && ($todo->createdBy === $this->userId || $this->groups->isLead($todo->group));
    }

    /** @return list<\ilFormPropertyGUI> the groups offered to tick, and the tree for all others */
    private function groupChoice(\ilPropertyFormGUI $form): array
    {
        $offered = $this->groups->offered();
        $more = $this->groupPicker($form);
        // the place the administration chose is gone: nothing to choose from the tree
        $closed = TodoGroups::area() > 0 && !TodoGroups::isAlive(TodoGroups::area());
        if ($offered === [] && $closed) {
            $none = new \ilNonEditableValueGUI($this->plugin->txt('todo_for'), 'groups');
            $none->setValue($this->plugin->txt('todo_area_gone'));
            return [$none];
        }
        if ($offered === []) {
            $more->setTitle($this->plugin->txt('todo_for'));
            return [$more];
        }
        $input = new \ilCheckboxGroupInputGUI($this->plugin->txt('todo_for'), 'groups');
        foreach ($offered as $refId => $group) {
            $place = $group['place'] !== '' ? ' <small>' . Todo::e($group['place']) . '</small>' : '';
            $input->addOption(new \ilCheckboxOption(Todo::e($group['title']) . $place, (string) $refId));
        }
        if (count($offered) === 1) {
            $input->setValue([(string) array_key_first($offered)]);
        }
        return $closed ? [$input] : [$input, $more];
    }

    /** All groups and courses the teacher can see, only in the place the administration chose. */
    private function groupPicker(\ilPropertyFormGUI $form): \ilRepositorySelector2InputGUI
    {
        $input = new \ilRepositorySelector2InputGUI($this->plugin->txt('todo_for_other'), self::MORE, true, $form);
        $explorer = $input->getExplorerGUI();
        $area = TodoGroups::area();
        $explorer->setRootId(TodoGroups::isAlive($area) ? $area : ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'fold', 'crs', 'grp']);
        $explorer->setSelectableTypes(['crs', 'grp']);
        // else the tree greys out the groups the teacher is no member of
        $explorer->setClickablePermission('visible');
        return $input;
    }

    /** The form as it was sent; of the tree only what may be chosen, so that no other title is shown. */
    private function refill(\ilPropertyFormGUI $form): void
    {
        $form->setValuesByPost();
        $post = $this->dic->http()->request()->getParsedBody();
        $more = $form->getItemByPostVar(self::MORE);
        if ($more instanceof \ilRepositorySelector2InputGUI) {
            $ids = is_array($post) ? array_filter((array) ($post[self::MORE] ?? []), is_scalar(...)) : [];
            $more->setValue(array_values(array_filter(array_map('intval', $ids), $this->groups->mayGive(...))));
        }
    }

    /** @return list<int> ticked or taken from the tree, not checked yet */
    private function chosenGroups(): array
    {
        $post = $this->dic->http()->request()->getParsedBody();
        $post = is_array($post) ? $post : [];
        $ids = array_map(static fn(mixed $id): int => is_scalar($id) ? (int) $id : 0, [...(array) ($post['groups'] ?? []), ...(array) ($post[self::MORE] ?? [])]);
        return array_values(array_unique(array_filter($ids)));
    }

    private function picker(\ilPropertyFormGUI $form): \ilRepositorySelector2InputGUI
    {
        return MaterialGui::picker($this->plugin, $form, 0);
    }

    private function attachChoice(\ilPropertyFormGUI $form, ?Todo $todo, array $first): \ilRadioGroupInputGUI
    {
        $input = new \ilRadioGroupInputGUI($this->plugin->txt('todo_open_label'), 'attach');
        $shown = [];
        $add = function (int $refId, int $subId) use ($input, $todo, &$shown): void {
            foreach ($this->options($refId, $subId) as $value => [$text, $info]) {
                if (!isset($shown[$value])) {
                    $shown[$value] = true;
                    $option = new \ilRadioOption(Material::icon($refId) . '<span><b>' . Todo::e($text) . '</b>' . ($info !== '' ? '<small>' . Todo::e($info) . '</small>' : '') . '</span>', $value);
                    if ($todo === null && $subId > 0) {
                        $this->addAssignLink($option, $refId, $subId);
                    }
                    $input->addOption($option);
                }
            }
        };
        foreach ($first as $refId) {
            $add($refId, 0);
        }
        // what it has now, even if it was opened long ago
        if ($todo !== null && $todo->refId > 0 && Material::alive($todo->refId, $todo->subId)) {
            $add($todo->refId, $todo->subId);
        }
        $made = GroupExercise::made($this->dic->database());
        $count = 0;
        foreach (OpenedInIlias::of($this->userId, MaterialGui::TYPES) as ['ref' => $refId, 'sub' => $subId]) {
            if ($count < self::RECENT_MAX && !in_array($refId, $made, true) && MaterialGui::mayAdd($refId, $subId)) {
                $add($refId, $subId);
                $count++;
            }
        }
        $tree = new \ilRadioOption('<span><b>' . Todo::e($this->plugin->txt($count > 0 ? 'todo_other' : 'cb_material_ilias')) . '</b></span>', self::TREE);
        $tree->addSubItem($this->picker($form));
        $input->addOption($tree);
        $input->addOption(new \ilRadioOption('<span><b>' . Todo::e($this->plugin->txt('todo_nothing')) . '</b></span>', self::NONE));
        $input->setValue(self::NONE);
        if ($this->tasks !== []) {
            $input->setInfo($this->plugin->txt('todo_exc_note'));
        }
        return $input;
    }

    /** Below a chosen page of a learning module: give it with its exercises, in the window of the other plugin. */
    private function addAssignLink(\ilRadioOption $option, int $refId, int $pageId): void
    {
        if (\ilObject::_lookupType($refId, true) !== 'lm') {
            return;
        }
        $url = PageTodos::assignUrl($refId, $pageId, $this->dic->ctrl()->getLinkTarget($this->gui, self::SHOW));
        if ($url !== '') {
            $link = new \ilCustomInputGUI();
            $link->setHtml('<a class="btn btn-default" href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . Todo::e($this->plugin->txt('todo_page_assign')) . '</a>');
            $option->addSubItem($link);
        }
    }

    /**
     * The groups that have this page with its exercises already.
     *
     * @return array{key: string, names: list<string>}
     */
    private function twice(int $refId, int $pageId): array
    {
        $names = [];
        if ($pageId > 0 && \ilObject::_lookupType($refId, true) === 'lm') {
            foreach (array_intersect_key(PageTodos::groupsWith($refId, $pageId), array_flip($this->chosenGroups())) as $group => $due) {
                if ($this->groups->mayGive($group)) {
                    $names[$group] = $this->groups->title($group) . ($due !== '' ? ' (' . sprintf($this->plugin->txt('cb_exc_due'), date('d.m.Y', (int) strtotime($due))) . ')' : '');
                }
            }
        }
        ksort($names);
        return ['key' => $names === [] ? '' : $refId . ':' . $pageId . ':' . implode(',', array_keys($names)), 'names' => array_values($names)];
    }

    /**
     * An exercise is offered by its open assignments: such a to-do stands in
     * "To-Dos" already, a second one would be double.
     *
     * @return array<string, array{0: string, 1: string}> value => title, line below
     */
    private function options(int $refId, int $subId): array
    {
        if ($subId === 0) {
            $tasks = array_slice($this->openTasks($refId), 0, self::TASKS_MAX);
            if ($tasks !== []) {
                return array_map(fn(array $t): array => [
                    $t['title'],
                    sprintf($this->plugin->txt('todo_exc_option'), $t['exercise']) . ', ' . ($t['due'] !== '' ? sprintf($this->plugin->txt('cb_exc_due'), date('d.m.Y', (int) strtotime($t['due']))) : $this->plugin->txt('cb_exc_no_due')),
                ], $tasks);
            }
        }
        $title = \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId));
        return [$refId . ':' . $subId . ':0' => $subId > 0 ? [(string) Material::pageTitle($refId, $subId), $title] : [$title, Material::place($refId)]];
    }

    /** @return array<string, array{ref: int, ass: int, title: string, due: string, exercise: string, offline: bool}> value of the choice => open assignment of an exercise somebody made */
    private function openTasks(int $refId): array
    {
        $list = [];
        if (\ilObject::_lookupType($refId, true) === 'exc' && !in_array($refId, GroupExercise::made($this->dic->database()), true)) {
            foreach (ExerciseTask::open([$refId], date('Y-m-d')) as $task) {
                $list[$refId . ':0:' . $task['ass']] = $task;
            }
        }
        $this->tasks = $list + $this->tasks;
        return $list;
    }

    // ---------------------------------------------------------------------
    // Reading the form
    // ---------------------------------------------------------------------

    private function posted(string $name): string
    {
        $post = $this->dic->http()->wrapper()->post();
        return $post->has($name) ? $post->retrieve($name, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->string(), $this->dic->refinery()->always('')])) : '';
    }

    /**
     * What was chosen in "Dazu öffnen".
     *
     * @return array{ref: int, sub: int, ass: int, several: bool, error: string} several: an exercise from the tree with more than one open assignment
     */
    private function attached(bool $new): array
    {
        $value = $this->posted('attach');
        $result = ['ref' => 0, 'sub' => 0, 'ass' => 0, 'several' => false, 'error' => ''];
        if ($value === '' || $value === self::NONE) {
            return $result;
        }
        if ($value === self::TREE) {
            $post = $this->dic->http()->request()->getParsedBody();
            $picked = is_array($post) ? ($post[MaterialGui::POSTVAR] ?? 0) : 0;
            $value = (int) (is_array($picked) ? reset($picked) : $picked) . ':0:0';
        }
        [$ref, $sub, $ass] = array_map('intval', explode(':', $value . ':0:0'));
        if (!MaterialGui::mayAdd($ref, $sub) || in_array($ref, GroupExercise::made($this->dic->database()), true)) {
            return ['error' => 'cb_material_not_readable'] + $result;
        }
        $tasks = $sub === 0 ? $this->openTasks($ref) : [];
        if ($tasks !== [] && !$new) {
            return ['error' => 'todo_exc_new'] + $result;
        }
        if ($ass === 0 && count($tasks) === 1) {
            $ass = reset($tasks)['ass'];
        }
        if ($ass > 0 && !isset($tasks[$ref . ':0:' . $ass])) {
            return ['error' => 'todo_gone'] + $result;
        }
        return ['ref' => $ref, 'sub' => $sub, 'ass' => $ass, 'several' => $ass === 0 && $tasks !== []] + $result;
    }

    /** @param array{error: string, ass: int} $attached */
    private function check(\ilPropertyFormGUI $form, array $attached): bool
    {
        /** @var \ilTextInputGUI $title */
        $title = $form->getItemByPostVar('title');
        /** @var \ilDateTimeInputGUI $due */
        $due = $form->getItemByPostVar('due');
        // Only while checking: an existing task brings text and date along, and
        // the browser would not send the form without them.
        $title->setRequired($attached['ass'] === 0);
        $ok = $form->checkInput();
        $day = $due->getDate()?->get(IL_CAL_DATE);
        if ($attached['ass'] === 0 && ($day === null || $day < date('Y-m-d'))) {
            $due->setAlert($this->plugin->txt('todo_past'));
            $ok = false;
        }
        if ($attached['error'] !== '') {
            $form->getItemByPostVar('attach')?->setAlert($this->plugin->txt($attached['error']));
            $ok = false;
        }
        // "Für" is only there for a new one; ticked or from the tree, one is enough
        $groups = $form->getItemByPostVar('groups') ?? $form->getItemByPostVar(self::MORE);
        $people = $form->getItemByPostVar(self::PEOPLE);
        if ($people !== null) {
            ['ids' => $ids, 'unknown' => $unknown] = $this->chosenPeople();
            if ($unknown !== []) {
                $people->setAlert(sprintf($this->plugin->txt('todo_person_unknown'), implode(', ', $unknown)));
                $ok = false;
            } elseif ($ids !== [] && $attached['ass'] > 0) {
                // the exercise already asks everybody taking part for it
                $people->setAlert($this->plugin->txt('todo_person_exercise'));
                $ok = false;
            } elseif ($ids === [] && $this->chosenGroups() === []) {
                $groups?->setAlert($this->plugin->txt('todo_group_missing'));
                $ok = false;
            }
        }
        if (!$ok) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('form_input_not_valid'));
            $this->refill($form);
        }
        $title->setRequired(false);
        return $ok;
    }

    private function give(): string
    {
        $attached = $this->attached(true);
        if ($attached['several']) {
            // the same form again, with the tasks of this exercise on top
            $form = $this->form(null, [$attached['ref']]);
            $form->checkInput();
            $this->refill($form);
            foreach (['title', 'due', 'groups', self::MORE, self::PEOPLE, 'attach'] as $name) {
                $form->getItemByPostVar($name)?->setAlert('');
            }
            /** @var \ilRadioGroupInputGUI $choice */
            $choice = $form->getItemByPostVar('attach');
            $choice->setValue((string) array_key_first($this->openTasks($attached['ref'])));
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', $this->plugin->txt('todo_exc_which'));
            return $this->page($form);
        }
        $form = $this->form(null);
        if (!$this->check($form, $attached)) {
            return $this->page($form);
        }
        $twice = $this->twice($attached['ref'], $attached['sub']);
        if ($twice['key'] !== '' && $twice['key'] !== $this->posted(self::TWICE)) {
            // the same form again; sent once more it is given
            $this->refill($form);
            $told = new \ilHiddenInputGUI(self::TWICE);
            $told->setValue($twice['key']);
            $form->addItem($told);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', Todo::e(sprintf($this->plugin->txt('todo_page_twice'), implode(', ', $twice['names']))));
            return $this->page($form);
        }
        $task = $attached['ass'] > 0 ? $this->openTasks($attached['ref'])[$attached['ref'] . ':0:' . $attached['ass']] : null;
        $day = $task === null ? (string) $form->getItemByPostVar('due')->getDate()->get(IL_CAL_DATE) : '';
        $given = [];
        $problems = [];
        $mailTo = [];
        $mails = (array) $form->getInput(self::MAIL);
        $remind = in_array(self::REMIND, $mails, true);
        foreach ($this->chosenGroups() as $group) {
            if (!$this->groups->mayGive($group)) {
                $problems[] = $this->plugin->txt('todo_group_not');
                continue;
            }
            $name = $this->groups->title($group);
            $reason = null;
            if ($task !== null) {
                $reason = $this->service->giveExercise($group, $task, $this->userId, $remind);
            } else {
                $this->service->give($group, (string) $form->getInput('title'), $day, $attached['ref'], $attached['sub'], $this->userId, $remind);
            }
            if ($reason !== null) {
                $problems[] = $name . ': ' . $this->plugin->txt($reason);
                continue;
            }
            $given[] = $name;
            $mailTo = [...$mailTo, ...GroupExercise::students($group)];
            if ($attached['ref'] > 0 && !$this->service->canOpen($group, $attached['ref'])) {
                $problems[] = $name . ': ' . sprintf($this->plugin->txt('todo_cannot_open'), Material::currentTitle($attached['ref'], $attached['sub']));
            }
        }
        foreach ($task === null ? $this->chosenPeople()['ids'] : [] as $usrId) {
            (new PersonTodos($this->dic->database(), $this->plugin))->give($usrId, (string) $form->getInput('title'), $day, $attached['ref'], $attached['sub'], $this->userId, $remind);
            $given[] = $name = PersonTodos::name($usrId);
            $mailTo[] = $usrId;
            if ($attached['ref'] > 0 && !$this->dic->access()->checkAccessOfUser($usrId, 'read', '', $attached['ref'])) {
                $problems[] = $name . ': ' . sprintf($this->plugin->txt('todo_person_cannot_open'), Material::currentTitle($attached['ref'], $attached['sub']));
            }
        }
        if ($given === []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', implode('<br>', array_map(Todo::e(...), array_unique($problems))));
            $this->refill($form);
            return $this->page($form);
        }
        if (in_array(self::NOW, $mails, true) && $mailTo !== []) {
            (new TodoMailer($this->dic->database(), $this->plugin))->announce($this->userId, $mailTo, $task['title'] ?? Todo::clean((string) $form->getInput('title')), $task['due'] ?? $day);
        }
        if ($problems !== []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', implode('<br>', array_map(Todo::e(...), array_unique($problems))), true);
        }
        $this->gui->back('success', sprintf($this->plugin->txt('todo_given_message'), implode(', ', $given)), self::SHOW);
    }

    private function update(): string
    {
        $todo = $this->todo();
        $attached = $this->attached(false);
        $form = $this->form($todo);
        if (!$this->check($form, $attached)) {
            return $this->editPage($form);
        }
        $day = (string) $form->getItemByPostVar('due')->getDate()->get(IL_CAL_DATE);
        if (!$this->service->change($todo, (string) $form->getInput('title'), $day, $attached['ref'], $attached['sub'], in_array(self::REMIND, (array) $form->getInput(self::MAIL), true))) {
            $this->gui->back('failure', $this->plugin->txt('todo_gone'), self::SHOW);
        }
        $reads = $attached['ref'] === 0 || ($todo->usrId > 0
            ? $this->dic->access()->checkAccessOfUser($todo->usrId, 'read', '', $attached['ref'])
            : $this->service->canOpen($todo->group, $attached['ref']));
        if (!$reads) {
            $name = $todo->usrId > 0 ? PersonTodos::name($todo->usrId) : $this->groups->title($todo->group);
            $this->dic->ui()->mainTemplate()->setOnScreenMessage('info', Todo::e($name . ': ' . sprintf($this->plugin->txt($todo->usrId > 0 ? 'todo_person_cannot_open' : 'todo_cannot_open'), Material::currentTitle($attached['ref'], $attached['sub']))), true);
        }
        $this->gui->back('success', $this->plugin->txt('todo_changed'), self::SHOW);
    }

    private function confirmDelete(): string
    {
        $todo = $this->todo();
        $confirm = new \ilConfirmationGUI();
        $confirm->setFormAction($this->dic->ctrl()->getFormAction($this->gui, 'delete'));
        $confirm->setHeaderText($this->plugin->txt($todo->usrId > 0 ? 'todo_delete_person' : ($todo->own ? 'todo_delete_sure' : 'todo_delete_exercise')));
        $confirm->addItem('todo', (string) $todo->id, Todo::e($todo->title . ' (' . $this->for($todo) . ')'));
        $confirm->setConfirm($this->dic->language()->txt('delete'), 'delete');
        $confirm->setCancel($this->dic->language()->txt('cancel'), self::SHOW);
        return $confirm->getHTML();
    }

    private function delete(): never
    {
        $todo = $this->todo();
        $this->service->delete($todo);
        $this->gui->back('success', $this->plugin->txt('todo_deleted'), self::SHOW);
    }
}
