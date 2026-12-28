<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Share;

use SchoolAdministration\Demo\Demo;
use SchoolAdministration\Hub\GroupLink;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Modules\ClassBook\BookTexts;
use SchoolAdministration\Modules\ClassBook\ClassBookSettings;
use SchoolAdministration\Modules\ClassBook\Data\Blocks;
use SchoolAdministration\Modules\ClassBook\Data\BookRepository;
use SchoolAdministration\Modules\ClassBook\Gui\Material;

/**
 * Closing an hour tells the class (user messages 2026-12-27, "es gibt ja
 * das neuigkeiten objekt", "es gibt ja todo"): a news item of the ILIAS
 * group and, for a task, an assignment of an ILIAS exercise in the group, so
 * that it stands in the core block "To-Dos". Both are ordinary ILIAS data and
 * stay when the plugin is gone. Nothing for demo objects.
 */
final class ClassShare
{
    public const NEWS_OFF = 'cb_share_news_off';
    public const NO_RIGHT = 'cb_share_no_right';

    private readonly ShareRepository $shared;
    private readonly BookRepository $books;
    private readonly ClassBookSettings $settings;

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
        $this->shared = new ShareRepository($db);
        $this->books = new BookRepository($db);
        $this->settings = new ClassBookSettings();
    }

    /** The class can be told: a group, not a demo, and the administration allows it. */
    public function isPossible(int $objId): bool
    {
        return ($this->settings->shareNews() || $this->settings->shareTasks()) && !Demo::isDemo($objId) && $this->group($objId) > 0;
    }

    private function group(int $objId): int
    {
        $group = (new GroupLink($this->db))->groupOf($objId);
        return GroupStaff::isGroup($group) ? $group : 0;
    }

    /** As sync(), for the pages: an error of ILIAS never costs the entries, they are saved already. */
    public function tell(int $entryId, int $objId, string $day, string $block, int $userId, bool $begin = true): array
    {
        try {
            return $this->sync($entryId, $objId, $day, $block, $userId, $begin);
        } catch (\Throwable $e) {
            global $DIC;
            $DIC->logger()->root()->error('xsa class book, telling the class: ' . $e->getMessage());
            return ['news' => false, 'task' => false, 'hint' => 'cb_share_failed'];
        }
    }

    /**
     * Brings news item and assignment in line with an hour. Before the hour
     * is closed for the first time nothing happens; afterwards also every
     * later change arrives.
     *
     * @param bool $begin false: only bring up to date what the class sees already (a mark changed in an old hour is no news)
     * @return array{news: bool, task: bool, hint: ?string} what the class sees now, and the language variable of a hint for the teacher
     */
    public function sync(int $entryId, int $objId, string $day, string $block, int $userId, bool $begin = true): array
    {
        $nothing = ['news' => false, 'task' => false, 'hint' => null];
        $was = $this->shared->hour($entryId, $day, $block);
        if (!$this->isPossible($objId) || !$this->shared->isOn($entryId)
            || $was === null && (!$begin || !isset($this->books->closed($entryId, $day, $day)[$day][$block]))) {
            return $nothing;
        }
        $text = $this->text($entryId, $day, $block);
        $group = $this->group($objId);
        $hint = null;
        $newsId = $was['news'] ?? 0;
        $taskId = $was['task'] ?? 0;
        $inExercise = false;
        $changed = $was === null || $was['hash'] !== $text->hash();
        if ($changed && $this->settings->shareNews()) {
            $newsId = $this->news($newsId, $group, $text, $userId);
        }
        if ($this->settings->shareTasks()) {
            if ($changed && $taskId > 0) {
                $taskId = $this->changeTask($taskId, $text);
            }
            $lesson = $this->books->lessons($entryId, $day, $day)[$day][$block] ?? BookRepository::NO_LESSON;
            if ($lesson['ass'] > 0) {
                [$inExercise, $hint] = $this->chosen($lesson, $group);
            }
            if ($taskId === 0 && self::isDue($text)) {
                $exercise = $this->exercise($entryId, $group);
                $taskId = $exercise !== null ? $this->addTask($exercise, $text) : 0;
                $hint = $taskId === 0 ? self::NO_RIGHT : null;
            }
        }
        if ($was !== null || $newsId > 0 || $text->hasTask()) {
            $this->shared->saveHour($entryId, $day, $block, $newsId, $taskId, $text->hash());
        }
        if ($newsId > 0 && self::newsInIlias() && !self::newsVisible($group)) {
            $hint ??= self::NEWS_OFF;
        }
        return ['news' => $newsId > 0 && self::newsInIlias() && self::newsVisible($group), 'task' => $inExercise || $taskId > 0 && $text->hasOwnTask(), 'hint' => $hint];
    }

    /**
     * A task of an exercise somebody made in ILIAS: "To-Dos" only shows it to
     * participants, so the class joins it. Only in the group of the class
     * and only by who may change the exercise.
     *
     * @return array{0: bool, 1: ?string} the class finds it in "To-Dos", and the language variable of a hint
     */
    private function chosen(array $lesson, int $group): array
    {
        global $DIC;
        $refId = $lesson['exc'];
        if (!ExerciseTask::alive($refId, $lesson['ass'])) {
            return [false, null];
        }
        $exercise = new \ilObjExercise($refId);
        if ($exercise->getOfflineStatus()) {
            return [false, 'cb_exc_offline'];
        }
        if (!$DIC->repositoryTree()->isGrandChild($group, $refId) || !$DIC->access()->checkAccess('write', '', $refId)) {
            return [false, null];
        }
        $this->members($exercise, $group);
        return [true, null];
    }

    /** A task of its own whose day has not passed. */
    private static function isDue(HourText $text): bool
    {
        return $text->hasOwnTask() && ($text->deadline() ?? PHP_INT_MAX) > time();
    }

    private function text(int $entryId, string $day, string $block): HourText
    {
        $lesson = $this->books->lessons($entryId, $day, $day)[$day][$block] ?? BookRepository::NO_LESSON;
        $files = new Material($this->plugin);
        $time = (int) strtotime($day);
        return new HourText(
            $lesson,
            sprintf($this->plugin->txt('cb_share_when'), $this->plugin->txt('cb_day_' . date('N', $time)), date('d.m.Y', $time), Blocks::label($block)),
            (new BookTexts($this->plugin))->taskLabel($lesson),
            $this->plugin->txt('cb_material'),
            array_map($files->link(...), $lesson['material']),
            $lesson['ass'] > 0 ? ExerciseTask::link($lesson, $this->plugin) : ''
        );
    }

    // ---------------------------------------------------------------------
    // News of the group
    // ---------------------------------------------------------------------

    /** Administration › News of ILIAS, off on a new installation. */
    public static function newsInIlias(): bool
    {
        global $DIC;
        return (bool) $DIC->settings()->get('block_activated_news');
    }

    private static function newsVisible(int $group): bool
    {
        $objId = \ilObject::_lookupObjId($group);
        return (bool) \ilContainer::_lookupContainerSetting($objId, 'cont_use_news', '1')
            && ((bool) \ilContainer::_lookupContainerSetting($objId, 'cont_show_news', '1') || (bool) \ilContainer::_lookupContainerSetting($objId, 'news_timeline'));
    }

    /** The news of the group are switched off and this class book would write some. */
    public function lacksNews(int $objId): bool
    {
        return $this->isPossible($objId) && $this->settings->shareNews() && self::newsInIlias() && !self::newsVisible($this->group($objId));
    }

    /** Only who may change the group in ILIAS. */
    public function mayTurnNewsOn(int $objId): bool
    {
        global $DIC;
        return $this->lacksNews($objId) && $DIC->access()->checkAccess('write', '', $this->group($objId));
    }

    /** The two ticks "News" in the settings of the group. */
    public function turnNewsOn(int $objId): void
    {
        if ($this->mayTurnNewsOn($objId)) {
            $group = \ilObject::_lookupObjId($this->group($objId));
            \ilContainer::_writeContainerSetting($group, 'cont_use_news', '1');
            \ilContainer::_writeContainerSetting($group, 'cont_show_news', '1');
        }
    }

    /** @return int id of the news item, 0: none */
    private function news(int $id, int $group, HourText $text, int $userId): int
    {
        $exists = $id > 0 && $this->db->fetchAssoc($this->db->queryF('SELECT id FROM il_news_item WHERE id = %s', ['integer'], [$id])) !== null;
        if ($text->isEmpty()) {
            if ($exists) {
                (new \ilNewsItem($id))->delete();
            }
            return 0;
        }
        $news = new \ilNewsItem($exists ? $id : 0);
        $news->setTitle($text->newsTitle());
        $news->setContent($text->newsHtml());
        $news->setContentHtml(true);
        if ($exists) {
            $news->setUpdateUserId($userId);
            $news->update();
            return $id;
        }
        $news->setContextObjId(\ilObject::_lookupObjId($group));
        $news->setContextObjType(\ilObject::_lookupType($group, true));
        $news->setPriority(NEWS_MESSAGE);
        // never "public": such news can be read without a login
        $news->setVisibility(NEWS_USERS);
        $news->setUserId($userId);
        $news->create();
        return $news->getId();
    }

    // ---------------------------------------------------------------------
    // Tasks: assignments of one exercise in the group
    // ---------------------------------------------------------------------

    private static function alive(int $refId): bool
    {
        return $refId > 0 && \ilObject::_lookupType($refId, true) === 'exc' && !\ilObject::_isInTrash($refId);
    }

    /** The exercise of the class book; made by the first person who may create one in the group. */
    private function exercise(int $entryId, int $group): ?\ilObjExercise
    {
        global $DIC;
        $refId = $this->shared->exercise($entryId);
        if (self::alive($refId)) {
            $exercise = new \ilObjExercise($refId);
            $this->members($exercise, $group);
            return $exercise;
        }
        if (!$DIC->rbac()->system()->checkAccess('create', $group, 'exc')) {
            return null;
        }
        $exercise = new \ilObjExercise();
        $exercise->setTitle($this->plugin->txt('cb_share_exercise'));
        $exercise->create();
        $exercise->createReference();
        $exercise->putInTree($group);
        $exercise->setPermissions($group);
        $exercise->saveData();
        $exercise->getObjectProperties()->storePropertyIsOnline(new \ilObjectPropertyIsOnline(true));
        $this->shared->saveExercise($entryId, $exercise->getRefId());
        $this->members($exercise, $group);
        // tasks entered before by people who may not make an exercise
        foreach ($this->shared->withoutTask($entryId) as [$day, $block]) {
            $text = $this->text($entryId, $day, $block);
            $hour = $this->shared->hour($entryId, $day, $block);
            if ($hour !== null && self::isDue($text)) {
                $this->shared->saveHour($entryId, $day, $block, $hour['news'], $this->addTask($exercise, $text), $hour['hash']);
            }
        }
        return $exercise;
    }

    /** "To-Dos" only shows tasks to participants of the exercise: everybody of the group who is no teacher. @return int number added */
    private function members(\ilObjExercise $exercise, int $group): int
    {
        $missing = array_diff(
            array_map('intval', \ilParticipants::getInstance($group)->getMembers()),
            array_keys(GroupStaff::of($group)),
            array_map('intval', \ilExerciseMembers::_getMembers($exercise->getId()))
        );
        if ($missing !== []) {
            (new \ilExerciseMembers($exercise))->assignMembers(array_values($missing));
        }
        return count($missing);
    }

    private function addTask(\ilObjExercise $exercise, HourText $text): int
    {
        $task = new \ilExAssignment();
        $task->setExerciseId($exercise->getId());
        $task->setType(\ilExAssignment::TYPE_TEXT);
        $task->setMandatory(false);
        $task->setDeadlineMode(\ilExAssignment::DEADLINE_ABSOLUTE);
        // without these three save() fails, they only matter for peer feedback
        $task->setPeerReviewValid(1);
        $task->setPeerReviewChars(null);
        $task->setPeerReviewCriteriaCatalogue(null);
        self::fill($task, $text);
        $task->save();
        return $task->getId();
    }

    private static function fill(\ilExAssignment $task, HourText $text): void
    {
        $task->setTitle($text->taskTitle());
        $task->setInstruction($text->taskHtml());
        $task->setDeadline($text->deadline());
    }

    /** @return int 0: there is none any more */
    private function changeTask(int $id, HourText $text): int
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT exc_id FROM exc_assignment WHERE id = %s', ['integer'], [$id]));
        if ($row === null) {
            return 0;
        }
        $task = new \ilExAssignment($id);
        if ($text->hasOwnTask()) {
            self::fill($task, $text);
            $task->update();
            return $id;
        }
        // taken out of the class book; what students handed in is never deleted
        $handedIn = $this->db->fetchAssoc($this->db->queryF('SELECT returned_id FROM exc_returned WHERE ass_id = %s', ['integer'], [$id])) !== null;
        if ($handedIn) {
            return $id;
        }
        $task->delete(new \ilObjExercise((int) $row['exc_id'], false));
        return 0;
    }

    /** People who joined a group later get its open tasks (hourly cron job). @return int number of people added */
    public function updateMembers(): int
    {
        $added = 0;
        foreach ($this->shared->exercises() as $book) {
            $group = $this->group($book['obj']);
            if ($group > 0 && self::alive($book['exercise'])) {
                try {
                    $added += $this->members(new \ilObjExercise($book['exercise']), $group);
                } catch (\Throwable) {
                    // one class with a problem never stops the others
                }
            }
        }
        return $added;
    }
}
