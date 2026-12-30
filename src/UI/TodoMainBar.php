<?php

declare(strict_types=1);

namespace SchoolAdministration\UI;

use ILIAS\GlobalScreen\Scope\MainMenu\Provider\AbstractStaticMainMenuPluginProvider;
use ILIAS\UI\Component\Symbol\Symbol;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Todo\OwnTodos;
use SchoolAdministration\Todo\TeacherWork;

/**
 * "To-dos" in the ILIAS main bar (user decision 2026-12-29): everybody sees
 * the own ones, with their number at the button, and teachers give some. For
 * every teacher, for everybody in a group or course with the plugin or with
 * to-dos, and for who has something open. A school that does not want the button
 * switches it off in ILIAS (Administration › Layout and Navigation › Main menu).
 */
final class TodoMainBar extends AbstractStaticMainMenuPluginProvider
{
    public function getStaticTopItems(): array
    {
        $dic = $this->dic;
        $title = $this->plugin->txt('todo_mainbar');
        [$shown, $open] = $this->state();
        try {
            $action = $dic->ctrl()->getLinkTargetByClass([\ilUIPluginRouterGUI::class, \ilSchoolAdministrationTodoGUI::class], 'show');
        } catch (\Throwable) {
            return [];
        }
        $ui = $dic->ui()->factory();
        $item = $this->mainmenu->topLinkItem($this->if->identifier('xsa_todos'))
            ->withTitle($title)
            ->withPosition(25)
            ->withSymbol($ui->symbol()->icon()->custom(\ilUtil::getImagePath('standard/icon_task.svg'), $title))
            ->withAction($action)
            ->withVisibilityCallable(static fn(): bool => $shown);
        if ($open > 0) {
            $dic->globalScreen()->layout()->meta()->addCss($this->plugin->getDirectory() . '/templates/css/mainbar.css');
            // Only a glyph can carry a number in ILIAS, like the bell at the top. Not with
            // withSymbol(): that fails for every glyph in ILIAS 10.
            $item->addSymbolDecorator(static fn(Symbol $symbol): Symbol => $ui->symbol()->glyph()->bulletlist()->withCounter($ui->counter()->novelty($open)));
        }
        return [$item];
    }

    public function getStaticSubItems(): array
    {
        return [];
    }

    /** @return array{0: bool, 1: int} the button is shown, number of open to-dos; an error never breaks a page */
    private function state(): array
    {
        try {
            $db = $this->dic->database();
            $userId = (int) $this->dic->user()->getId();
            if (GroupStaff::isTeacher($userId)) {
                return [true, $this->teacherCount($db, $userId)];
            }
            $open = OwnTodos::countOpen($db, $userId);
            return [OwnTodos::forUser($db, $userId) !== [] || OwnTodos::isInClass($db, $userId), $open];
        } catch (\Throwable) {
            return [false, 0];
        }
    }

    private function teacherCount(\ilDBInterface $db, int $userId): int
    {
        try {
            return TeacherWork::countOpen($db, $this->plugin, $userId);
        } catch (\Throwable) {
            return 0;
        }
    }
}
