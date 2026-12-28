<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Gui;

use ILIAS\FileUpload\DTO\UploadResult;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Data\Plan;
use SchoolAdministration\Modules\ClassBook\Share\ClassShare;
use SchoolAdministration\Modules\ClassBook\Share\ExerciseTask;
use SchoolAdministration\Modules\ClassBook\Share\ShareRepository;
use SchoolAdministration\UI\Intro;

/**
 * "Material hinzufügen" to an hour (user messages 2026-12-27): upload a file
 * or choose something in ILIAS. The class book only stores the reference. An
 * uploaded file becomes an ordinary ILIAS file in a folder of the group, with
 * the rights of the group: it stays when the plugin is gone.
 */
final class MaterialGui
{
    public const COMMAND = 'cbMaterial';
    public const REMOVE = 'cbMaterialRemove';
    private const ADD = 'cbMaterialAdd';
    /** "Zuletzt geöffnet" and "Zuletzt verwendet" above the form (user message 2026-12-28) */
    private const RECENT = 'cbMaterialRecent';
    private const F_RECENT = 'cb_recent';
    private const OPENED_MAX = 8;
    private const RECENT_MAX = 4;
    /** "Aus einer Übung wählen": a task of an existing exercise */
    public const TASK = 'cbMaterialTask';
    private const TASK_ADD = 'cbMaterialTaskAdd';
    /** "Ins Klassenbuch" on the page of an ILIAS object, see ToBookButton */
    public const FROM = 'cbMaterialFrom';
    private const FROM_ADD = 'cbMaterialFromAdd';
    /** Query parameter: the ILIAS object */
    public const P_REF = 'cb_ref';
    public const F_REMOVE_TASK = 'cb_task_remove';
    /** Value of the choice of a task: none, only a link as material */
    private const ONLY_LINK = 'link';
    public const F_REMOVE = 'cb_material';
    /** Post variable of the tree picker, see ilSchoolAdministrationEntryGUI */
    public const POSTVAR = 'cb_material_ref';
    private const TYPES = ['file', 'lm', 'htlm', 'sahs', 'exc', 'tst', 'webr', 'wiki', 'blog', 'glo', 'copa', 'mcst', 'frm', 'svy', 'fold'];

    private \ILIAS\DI\Container $dic;
    private int $userId;
    private int $entryId;

    public function __construct(
        private readonly \ilSchoolAdministrationEntryGUI $gui,
        private readonly \ilPlugin $plugin,
        private readonly BookRepository $repo
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->userId = (int) $DIC->user()->getId();
        $this->entryId = $gui->getEntry()->id;
    }

    /** Something in ILIAS this person may link to; $sub: one page of it. */
    public static function mayAdd(int $refId, int $sub = 0): bool
    {
        global $DIC;
        return $refId > 0 && in_array(\ilObject::_lookupType($refId, true), self::TYPES, true) && !\ilObject::_isInTrash($refId)
            && $DIC->access()->checkAccess('read', '', $refId)
            && ($sub === 0 || Material::pageTitle($refId, $sub) !== null);
    }

    public function execute(string $command, string $day, string $block): string
    {
        if ($command === self::FROM || $command === self::FROM_ADD) {
            return $this->from($command === self::FROM_ADD);
        }
        $plan = $this->repo->plan($this->entryId);
        if (!Plan::isDate($day) || !$plan->isDay($day) || !isset($this->blocks($day)[$block])) {
            $this->back('failure', $this->plugin->txt('cb_day_gone'), '', '');
        }
        $this->dic->ctrl()->setParameter($this->gui, 'cb_day', $day);
        $this->dic->ctrl()->setParameter($this->gui, 'cb_block', $block);
        return match ($command) {
            self::ADD => $this->add($day, $block),
            self::RECENT => $this->addRecent($day, $block),
            self::REMOVE => $this->remove($day, $block),
            self::TASK => $this->taskPage($day, $block),
            self::TASK_ADD => $this->addTask($day, $block),
            default => $this->page($this->form(), $day, $block),
        };
    }

    private function blocks(string $day): array
    {
        $used = ($this->repo->marks($this->entryId, $day, $day)[$day] ?? []) + ($this->repo->lessons($this->entryId, $day, $day)[$day] ?? []);
        return (new ClassBookSettings())->blocks()->forDay(array_map('strval', array_keys($used)));
    }

    /** The message may hold a title from ILIAS. */
    private function back(string $type, string $text, string $day, string $block): never
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, self::text($text), true);
        $this->dic->ctrl()->setParameter($this->gui, 'cb_day', $day !== '' ? $day : null);
        $this->dic->ctrl()->setParameter($this->gui, 'cb_block', $block !== '' ? $block : null);
        $this->dic->ctrl()->redirect($this->gui, 'cbShow');
        exit;
    }

    // ---------------------------------------------------------------------
    // The form
    // ---------------------------------------------------------------------

    private function page(\ilPropertyFormGUI $form, string $day, string $block): string
    {
        $text = static fn(string $t): string => '<p>' . htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        return Intro::compose($this->plugin, $text($this->plugin->txt('cb_material_info')),
            $text(sprintf($this->plugin->txt('cb_material_info_more'), $this->plugin->txt('cb_material_folder'))), 'cb_material_info')
            . $this->recent($day, $block) . $form->getHTML();
    }

    /** What this person opened in ILIAS last, then what she added last; one tap takes it. */
    private function recent(string $day, string $block): string
    {
        $shown = $this->known($day, $block);
        $made = array_column((new ShareRepository($this->dic->database()))->exercises(), 'exercise');
        $html = '';
        // folders are only the way to something, they would fill the list
        foreach ([
            ['cb_material_opened', OpenedInIlias::of($this->userId, array_values(array_diff(self::TYPES, ['fold']))), self::OPENED_MAX],
            ['cb_material_recent', $this->repo->recentMaterial($this->userId, 5 * self::RECENT_MAX), self::RECENT_MAX],
        ] as [$title, $list, $max]) {
            $rows = [];
            foreach ($list as ['ref' => $refId, 'sub' => $sub]) {
                $key = $refId . ':' . $sub;
                // some of them may be deleted or closed by now; an exercise a class book made itself is no choice
                if (count($rows) < $max && !in_array($key, $shown, true) && !in_array($refId, $made, true) && self::mayAdd($refId, $sub)) {
                    $shown[] = $key;
                    $rows[] = '<li>' . $this->recentButton($refId, $sub) . '</li>';
                }
            }
            $list = $rows === [] ? '' : '<ul>' . implode('', $rows) . '</ul>';
            if ($rows === [] && $title === 'cb_material_opened') {
                $list = $this->nothingOpened();
            }
            $html .= $list === '' ? '' : '<h3>' . self::text($this->plugin->txt($title)) . '</h3>' . $list;
        }
        return '<form method="post" class="xsa-cb-recent" action="' . htmlspecialchars($this->dic->ctrl()->getFormAction($this->gui, self::RECENT), ENT_QUOTES) . '">'
            . '<input type="hidden" name="cmd[' . self::RECENT . ']" value="1">' . $html . '</form>';
    }

    /** One sentence instead of an empty place: what will stand here, or that ILIAS is not to remember it. */
    private function nothingOpened(): string
    {
        if (!OpenedInIlias::isOff()) {
            return '<p>' . self::text($this->plugin->txt('cb_material_opened_none')) . '</p>';
        }
        // the same link as in the menu of the person
        return '<p>' . self::text($this->plugin->txt('cb_material_opened_off')) . ' <a href="ilias.php?baseClass=ilDashboardGUI&amp;cmd=jumpToSettings">'
            . self::text($this->plugin->txt('cb_material_opened_settings')) . '</a></p>';
    }

    private function recentButton(int $refId, int $sub): string
    {
        $objId = \ilObject::_lookupObjId($refId);
        $type = \ilObject::_lookupType($objId);
        $title = \ilObject::_lookupTitle($objId);
        if ($sub > 0) {
            $where = $title;
            $title = (string) Material::pageTitle($refId, $sub);
        } else {
            // the group or course tells apart files of several classes
            $tree = $this->dic->repositoryTree();
            $parent = (int) $tree->checkForParentType($refId, 'grp') ?: (int) $tree->checkForParentType($refId, 'crs') ?: (int) $tree->getParentId($refId);
            $where = $parent > ROOT_FOLDER_ID ? \ilObject::_lookupTitle(\ilObject::_lookupObjId($parent)) : '';
        }
        $icon = $this->dic->ui()->factory()->symbol()->icon()->custom(\ilObject::_getIcon($objId, 'small', $type), $this->dic->language()->txt('obj_' . $type));
        return '<button type="submit" name="' . self::F_RECENT . '" value="' . $refId . ':' . $sub . '">' . $this->dic->ui()->renderer()->render($icon)
            . '<span><b>' . self::text($title) . '</b>' . ($where !== '' ? '<small>' . self::text($where) . '</small>' : '') . '</span></button>';
    }

    /** @return list<string> "ref:sub" of the material this hour has */
    private function known(string $day, string $block): array
    {
        return array_map(static fn(array $m): string => $m['ref'] . ':' . $m['sub'], $this->repo->lessons($this->entryId, $day, $day)[$day][$block]['material'] ?? []);
    }

    /** Only the tree, for its async requests. */
    public static function pickerForm(\ilPlugin $plugin, int $objId): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->addItem(self::picker($plugin, $form, $objId));
        return $form;
    }

    private static function picker(\ilPlugin $plugin, \ilPropertyFormGUI $form, int $objId): \ilRepositorySelector2InputGUI
    {
        $input = new \ilRepositorySelector2InputGUI($plugin->txt('cb_material_object'), self::POSTVAR, false, $form);
        $input->setRequired(true);
        $explorer = $input->getExplorerGUI();
        $explorer->setRootId(ROOT_FOLDER_ID);
        $explorer->setTypeWhiteList(['root', 'cat', 'crs', 'grp', ...self::TYPES]);
        $explorer->setSelectableTypes(self::TYPES);
        // the tree opens at the group of the class
        $group = self::group($objId);
        if ($group > 0) {
            $explorer->setPathOpen($group);
        }
        return $input;
    }

    private function form(): \ilPropertyFormGUI
    {
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->plugin->txt('cb_material_add'));
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, self::ADD));
        $mayUpload = $this->target() !== null;

        $source = new \ilRadioGroupInputGUI($this->plugin->txt('cb_material_source'), 'source');
        $upload = new \ilRadioOption($this->plugin->txt('cb_material_upload'), 'upload');
        $file = new \ilFileInputGUI($this->plugin->txt('cb_material_file'), 'file');
        $file->setRequired(true);
        if ($mayUpload) {
            $upload->addSubItem($file);
        } else {
            $upload->setDisabled(true);
            $upload->setInfo($this->plugin->txt('cb_material_no_group'));
        }
        $source->addOption($upload);
        $ilias = new \ilRadioOption($this->plugin->txt('cb_material_ilias'), 'ilias');
        $ilias->addSubItem(self::picker($this->plugin, $form, $this->gui->getEntry()->objId));
        $source->addOption($ilias);
        $source->setValue($mayUpload && !$this->dic->http()->wrapper()->query()->has('cb_source') ? 'upload' : 'ilias');
        $form->addItem($source);

        $form->addCommandButton(self::ADD, $this->dic->language()->txt('add'));
        $form->addCommandButton('cbShow', $this->dic->language()->txt('cancel'));
        return $form;
    }

    // ---------------------------------------------------------------------
    // Adding and removing
    // ---------------------------------------------------------------------

    private function add(string $day, string $block): string
    {
        $form = $this->form();
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $this->page($form, $day, $block);
        }
        if ((string) $form->getInput('source') === 'ilias') {
            $value = $form->getInput(self::POSTVAR);
            $refId = (int) (is_array($value) ? reset($value) : $value);
            if (!self::mayAdd($refId)) {
                return $this->refused($form, 'cb_material_not_readable', $day, $block);
            }
            $this->choose($day, $block, $refId);
        }
        $refId = $this->upload();
        if ($refId === 0) {
            return $this->refused($form, 'cb_material_failed', $day, $block);
        }
        $this->link($day, $block, $refId);
    }

    private function addRecent(string $day, string $block): never
    {
        $post = $this->dic->http()->wrapper()->post();
        $value = $post->has(self::F_RECENT) ? $post->retrieve(self::F_RECENT, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->string(), $this->dic->refinery()->always('')])) : '';
        [$refId, $sub] = array_map('intval', explode(':', $value . ':0'));
        if (!self::mayAdd($refId, $sub)) {
            $this->back('failure', $this->plugin->txt('cb_material_not_readable'), $day, $block);
        }
        if ($sub > 0) {
            $this->link($day, $block, $refId, $sub);
        }
        $this->choose($day, $block, $refId);
    }

    /** Something in ILIAS was chosen. An exercise: is one of its assignments the task? */
    private function choose(string $day, string $block, int $refId): never
    {
        if ($this->assignments([$refId], $day) !== []) {
            $this->dic->ctrl()->setParameter($this->gui, self::P_REF, $refId);
            $this->dic->ctrl()->redirect($this->gui, self::TASK);
        }
        $this->link($day, $block, $refId);
    }

    /** Stores the reference and goes back to the hour. */
    private function link(string $day, string $block, int $refId, int $sub = 0): never
    {
        $title = Material::currentTitle($refId, $sub);
        if (!in_array($refId . ':' . $sub, $this->known($day, $block), true)) {
            $this->repo->enter($this->entryId, $day, $block, $this->userId);
            $this->repo->addMaterial($this->entryId, $day, $block, $refId, $sub, $title, $this->userId);
            $this->repo->log($this->entryId, $day, $block, 0, 'material', '', $title, $this->userId);
            $this->tell($day, $block);
        }
        $this->back('success', sprintf($this->plugin->txt('cb_material_added'), $title), $day, $block);
    }

    /** A closed hour stands in the news of the group already. */
    private function tell(string $day, string $block): void
    {
        (new ClassShare($this->dic->database(), $this->plugin))->tell($this->entryId, $this->gui->getEntry()->objId, $day, $block, $this->userId);
    }

    private function refused(\ilPropertyFormGUI $form, string $key, string $day, string $block): string
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->plugin->txt($key));
        $form->setValuesByPost();
        return $this->page($form, $day, $block);
    }

    /** Only the link goes, the ILIAS object stays. */
    private function remove(string $day, string $block): never
    {
        $post = $this->dic->http()->wrapper()->post();
        if ($post->has(self::F_REMOVE_TASK)) {
            $this->removeTask($day, $block);
        }
        $id = $post->has(self::F_REMOVE) ? $post->retrieve(self::F_REMOVE, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->int(), $this->dic->refinery()->always(0)])) : 0;
        foreach ($this->repo->lessons($this->entryId, $day, $day)[$day][$block]['material'] ?? [] as $m) {
            if ($m['id'] === $id) {
                $title = (new Material($this->plugin))->title($m);
                $this->repo->log($this->entryId, $day, $block, 0, 'material', $title, '', $this->userId);
                $this->repo->removeMaterial($this->entryId, $id);
                if (!isset($this->repo->marks($this->entryId, $day, $day)[$day][$block]) && !isset($this->repo->lessons($this->entryId, $day, $day)[$day][$block])) {
                    $this->repo->forget($this->entryId, $day, $block);
                }
                $this->tell($day, $block);
                $this->back('success', sprintf($this->plugin->txt('cb_material_removed'), $title), $day, $block);
            }
        }
        $this->dic->ctrl()->redirect($this->gui, 'cbShow');
        exit;
    }

    // ---------------------------------------------------------------------
    // A task of an existing exercise
    // ---------------------------------------------------------------------

    private function refId(): int
    {
        $query = $this->dic->http()->wrapper()->query();
        return $query->has(self::P_REF) ? $query->retrieve(self::P_REF, $this->dic->refinery()->byTrying([$this->dic->refinery()->kindlyTo()->int(), $this->dic->refinery()->always(0)])) : 0;
    }

    /** @param list<int> $refIds @return array<string, array{ref: int, ass: int, title: string, due: string, exercise: string, offline: bool}> */
    private function assignments(array $refIds, string $day): array
    {
        // an exercise a class book made itself is no choice
        $made = array_column((new ShareRepository($this->dic->database()))->exercises(), 'exercise');
        return ExerciseTask::open(array_values(array_diff($refIds, $made)), $day);
    }

    /** The assignments as a choice, null: there are none. */
    private function choice(array $assignments, bool $withLink): ?\ilRadioGroupInputGUI
    {
        if ($assignments === []) {
            return null;
        }
        $input = new \ilRadioGroupInputGUI($this->plugin->txt('cb_exc_which'), 'task');
        $input->setRequired(true);
        $several = count(array_unique(array_column($assignments, 'ref'))) > 1;
        foreach ($assignments as $key => $a) {
            $info = array_filter([
                $several ? $a['exercise'] : '',
                $a['due'] !== '' ? sprintf($this->plugin->txt('cb_exc_due'), date('d.m.Y', (int) strtotime($a['due']))) : $this->plugin->txt('cb_exc_no_due'),
                $a['offline'] ? $this->plugin->txt('cb_exc_offline') : '',
            ]);
            $input->addOption(new \ilRadioOption(self::text($a['title']), $key, self::text(implode(', ', $info))));
        }
        if ($withLink) {
            $input->addOption(new \ilRadioOption($this->plugin->txt('cb_exc_only_link'), self::ONLY_LINK));
        }
        $input->setValue((string) array_key_first($assignments));
        return $input;
    }

    private static function text(string $value): string
    {
        return str_replace(['{', '}'], ['&#123;', '&#125;'], htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** Of the exercise chosen before, else of all exercises of the group. */
    private function taskChoices(string $day): array
    {
        $refId = $this->refId();
        return $this->assignments($refId > 0 ? [$refId] : ExerciseTask::ofClass($this->gui->getEntry()->objId), $day);
    }

    private function taskForm(string $day): ?\ilPropertyFormGUI
    {
        $refId = $this->refId();
        $choice = $this->choice($this->taskChoices($day), $refId > 0);
        if ($choice === null) {
            return null;
        }
        $form = new \ilPropertyFormGUI();
        $form->setTitle($this->plugin->txt('cb_exc_title'));
        $this->dic->ctrl()->setParameter($this->gui, self::P_REF, $refId > 0 ? $refId : null);
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, self::TASK_ADD));
        $form->addItem($choice);
        $form->addCommandButton(self::TASK_ADD, $this->plugin->txt('cb_exc_take'));
        $form->addCommandButton('cbShow', $this->dic->language()->txt('cancel'));
        return $form;
    }

    private function taskPage(string $day, string $block): string
    {
        $form = $this->taskForm($day);
        $elsewhere = '';
        if ($this->refId() === 0) {
            $this->dic->ctrl()->setParameter($this->gui, 'cb_source', 'ilias');
            $elsewhere = '<p><a href="' . htmlspecialchars($this->dic->ctrl()->getLinkTarget($this->gui, self::COMMAND), ENT_QUOTES) . '">' . self::text($this->plugin->txt('cb_exc_elsewhere')) . '</a></p>';
            $this->dic->ctrl()->setParameter($this->gui, 'cb_source', null);
        }
        if ($form === null) {
            $box = $this->dic->ui()->factory()->messageBox()->info($this->plugin->txt('cb_exc_none'));
            return $this->dic->ui()->renderer()->render($box) . $elsewhere;
        }
        $task = $this->repo->lessons($this->entryId, $day, $day)[$day][$block]['task'] ?? '';
        $line = $task === '' ? $this->plugin->txt('cb_exc_info') : sprintf($this->plugin->txt('cb_exc_replaces'), $task);
        return Intro::compose($this->plugin, '<p>' . self::text($line) . '</p>', '<p>' . self::text($this->plugin->txt('cb_exc_info_more')) . '</p>', 'cb_exc_info')
            . $form->getHTML() . $elsewhere;
    }

    private function addTask(string $day, string $block): string
    {
        $form = $this->taskForm($day);
        if ($form === null) {
            return $this->taskPage($day, $block);
        }
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            return $form->getHTML();
        }
        $this->take($day, $block, (string) $form->getInput('task'), $this->taskChoices($day), $this->refId());
    }

    /** What was chosen: a task, or only the link to the exercise. */
    private function take(string $day, string $block, string $value, array $assignments, int $refId): never
    {
        if ($value === self::ONLY_LINK && $refId > 0) {
            $this->link($day, $block, $refId);
        }
        $chosen = $assignments[$value] ?? null;
        if ($chosen === null) {
            $this->back('failure', $this->plugin->txt('cb_material_not_readable'), $day, $block);
        }
        $this->storeTask($day, $block, ['task' => $chosen['title'], 'due' => $chosen['due'], 'ass' => $chosen['ass'], 'exc' => $chosen['ref']]);
        $this->back('success', sprintf($this->plugin->txt('cb_exc_taken'), $chosen['title']), $day, $block);
    }

    /** @param array{task: string, due: string, ass: int, exc: int} $task */
    private function storeTask(string $day, string $block, array $task): void
    {
        $now = $this->repo->lessons($this->entryId, $day, $day)[$day][$block] ?? BookRepository::NO_LESSON;
        $this->repo->enter($this->entryId, $day, $block, $this->userId);
        foreach (['task', 'due'] as $field) {
            $this->repo->log($this->entryId, $day, $block, 0, $field, $now[$field], $task[$field], $this->userId);
        }
        $this->repo->saveLesson($this->entryId, $day, $block, $task + $now, $this->userId);
        if (!isset($this->repo->marks($this->entryId, $day, $day)[$day][$block]) && !isset($this->repo->lessons($this->entryId, $day, $day)[$day][$block])) {
            $this->repo->forget($this->entryId, $day, $block);
        }
        $this->tell($day, $block);
    }

    /** Only out of the class book, the exercise stays as it is. */
    private function removeTask(string $day, string $block): never
    {
        $lesson = $this->repo->lessons($this->entryId, $day, $day)[$day][$block] ?? BookRepository::NO_LESSON;
        if ($lesson['ass'] === 0) {
            $this->back('info', $this->plugin->txt('cb_task_none'), $day, $block);
        }
        $this->storeTask($day, $block, ['task' => '', 'due' => '', 'ass' => 0, 'exc' => 0]);
        $this->back('success', sprintf($this->plugin->txt('cb_material_removed'), $lesson['task']), $day, $block);
    }

    // ---------------------------------------------------------------------
    // "Ins Klassenbuch" from the page of an ILIAS object
    // ---------------------------------------------------------------------

    private function from(bool $save): string
    {
        $refId = $this->refId();
        $plan = $this->repo->plan($this->entryId);
        $today = $plan->nearest(date('Y-m-d'));
        if (!self::mayAdd($refId) || $today === null) {
            $this->back('failure', $this->plugin->txt($today === null ? 'cb_day_gone' : 'cb_material_not_readable'), '', '');
        }
        $this->dic->ctrl()->setParameter($this->gui, self::P_REF, $refId);
        $form = new \ilPropertyFormGUI();
        $form->setTitle(sprintf($this->plugin->txt('cb_to_book_title'), self::text(\ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)))));
        $form->setFormAction($this->dic->ctrl()->getFormAction($this->gui, self::FROM_ADD));
        $date = new \ilDateTimeInputGUI($this->plugin->txt('cb_to_book_day'), 'day');
        $date->setRequired(true);
        $date->setDate(new \ilDate($today, IL_CAL_DATE));
        $form->addItem($date);
        $settings = (new ClassBookSettings())->blocks();
        $hour = new \ilRadioGroupInputGUI($this->plugin->txt('cb_hour'), 'block');
        $hour->setRequired(true);
        foreach ($settings->forDay([]) as $key => $times) {
            $time = Blocks::times($times);
            $hour->addOption(new \ilRadioOption(Blocks::label((string) $key) . ($time !== '' ? ' (' . $time . ')' : ''), (string) $key));
        }
        $hour->setValue($settings->at(date('H:i')) ?? (string) array_key_first($settings->forDay([])));
        $form->addItem($hour);
        $assignments = $this->assignments([$refId], date('Y-m-d'));
        $choice = $this->choice($assignments, true);
        if ($choice !== null) {
            $form->addItem($choice);
        }
        $form->addCommandButton(self::FROM_ADD, $this->dic->language()->txt('add'));
        if ($save) {
            if (!$form->checkInput()) {
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $day = (string) $date->getDate()?->get(IL_CAL_DATE);
            $block = (string) $form->getInput('block');
            if (!Plan::isDate($day) || !$plan->isDay($day) || !isset($this->blocks($day)[$block])) {
                $date->setAlert($this->plugin->txt('cb_to_book_no_day'));
                $this->dic->ui()->mainTemplate()->setOnScreenMessage('failure', $this->dic->language()->txt('form_input_not_valid'));
                $form->setValuesByPost();
                return $form->getHTML();
            }
            $this->take($day, $block, $choice !== null ? (string) $form->getInput('task') : self::ONLY_LINK, $assignments, $refId);
        }
        return $form->getHTML();
    }

    // ---------------------------------------------------------------------
    // The file in the group
    // ---------------------------------------------------------------------

    private function mayCreate(int $refId, string $type): bool
    {
        return $this->dic->rbac()->system()->checkAccess('create', $refId, $type);
    }

    /** Group or course of the class, 0: none. */
    private static function group(int $objId): int
    {
        global $DIC;
        $group = (new GroupLink($DIC->database()))->groupOf($objId);
        return $group > 0 && \ilObject::_exists($group, true) && !\ilObject::_isInTrash($group) ? $group : 0;
    }

    /** @return array{0: int, 1: bool}|null container and "make the folder first"; null: this person may not upload */
    private function target(): ?array
    {
        $group = self::group($this->gui->getEntry()->objId);
        if ($group === 0) {
            return null;
        }
        $folder = $this->repo->folder($this->entryId);
        if ($folder > 0 && \ilObject::_exists($folder, true) && !\ilObject::_isInTrash($folder) && $this->dic->repositoryTree()->isGrandChild($group, $folder)) {
            return $this->mayCreate($folder, 'file') ? [$folder, false] : null;
        }
        if (!$this->mayCreate($group, 'file')) {
            return null;
        }
        return [$group, $this->mayCreate($group, 'fold')];
    }

    /** @return int ref id of the new ILIAS file, 0: failed */
    private function upload(): int
    {
        $target = $this->target();
        $upload = $this->dic->upload();
        if (!$upload->hasBeenProcessed()) {
            $upload->process();
        }
        $results = array_values(array_filter($upload->getResults(), static fn(UploadResult $r): bool => $r->isOK()));
        if ($target === null || $results === []) {
            return 0;
        }
        [$parent, $withFolder] = $target;
        if ($withFolder) {
            $folder = new \ilObjFolder();
            $folder->setTitle($this->plugin->txt('cb_material_folder'));
            $parent = self::place($folder, $parent);
            $this->repo->saveFolder($this->entryId, $parent);
        }
        $file = new \ilObjFile();
        $file->setTitle($results[0]->getName());
        $file->setFileName($results[0]->getName());
        $refId = self::place($file, $parent);
        try {
            $file->appendUpload($results[0], $results[0]->getName());
        } catch (\Throwable) {
            $file->delete();
            return 0;
        }
        return $refId;
    }

    /** As in core: create, put into the tree, take over the rights of the container. */
    private static function place(\ilObject $object, int $parent): int
    {
        $object->create();
        $object->createReference();
        $object->putInTree($parent);
        $object->setPermissions($parent);
        return $object->getRefId();
    }
}
