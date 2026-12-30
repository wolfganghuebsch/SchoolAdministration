<?php

declare(strict_types=1);

use SchoolAdministration\Feedback\Feedback;
use SchoolAdministration\Feedback\PageSource;
use SchoolAdministration\Help\Gui\HelpButtons;
use SchoolAdministration\Help\Gui\HelpPage;
use SchoolAdministration\Hub\GroupStaff;
use SchoolAdministration\Todo\Gui\StudentTodos;
use SchoolAdministration\Todo\Gui\TeacherTodos;
use SchoolAdministration\Todo\PageTodos;
use SchoolAdministration\Todo\Todo;
use SchoolAdministration\UI\FormToken;

/**
 * "To-dos", opened from the ILIAS main bar (user message 2026-12-29):
 * everybody sees and ticks off the own ones, teachers have a second tab to give
 * to-dos to groups, courses and single people. What a person may see or change is asked again with every
 * command; the numbers in links are never trusted.
 *
 * @ilCtrl_isCalledBy ilSchoolAdministrationTodoGUI: ilUIPluginRouterGUI
 * @ilCtrl_Calls ilSchoolAdministrationTodoGUI: ilPropertyFormGUI
 */
class ilSchoolAdministrationTodoGUI implements ilCtrlSecurityInterface
{
    private const HELP = 'help';

    /** What changes something: ILIAS then only takes it with its token. */
    public function getUnsafeGetCommands(): array
    {
        return ['tick', 'give', 'update', 'delete'];
    }

    public function getSafePostCommands(): array
    {
        return [];
    }

    public function executeCommand(): void
    {
        global $DIC;
        /** @var ilSchoolAdministrationPlugin $plugin */
        $plugin = $DIC['component.factory']->getPlugin('xsa');
        $userId = (int) $DIC->user()->getId();
        if ($userId === 0 || $userId === ANONYMOUS_USER_ID) {
            $DIC->ctrl()->redirectToURL('login.php');
        }
        $teacher = GroupStaff::isTeacher($userId);
        // requests of the trees (material, other groups)
        if (strtolower((string) $DIC->ctrl()->getNextClass($this)) === strtolower(ilPropertyFormGUI::class)) {
            if ($teacher) {
                $DIC->ctrl()->forwardCommand((new TeacherTodos($this, $plugin))->pickerForm());
            }
            return;
        }
        $cmd = (string) $DIC->ctrl()->getCmd('show');
        FormToken::check($this, 'show', $plugin);
        if ($teacher && $cmd === TeacherTodos::NAMES) {
            (new TeacherTodos($this, $plugin))->sendNames();
        }
        PageTodos::forget();
        $tpl = $DIC->ui()->mainTemplate();
        $tpl->loadStandardTemplate();
        $tpl->addCss($plugin->getDirectory() . '/templates/css/touch.css');
        $tpl->addCss($plugin->getDirectory() . '/templates/css/todo.css');
        $tpl->setTitle($plugin->txt('todo_mainbar'));
        PageSource::set(Feedback::PLUGIN, $plugin->txt('todo_mainbar'));
        $tpl->setTitleIcon(ilUtil::getImagePath('standard/icon_task.svg'));
        if ($teacher && $cmd === self::HELP) {
            $tpl->setContent((new HelpPage($this, self::HELP, $plugin, false))->render($DIC->ctrl()->getLinkTarget($this, 'show')));
        } elseif ($teacher) {
            // two tabs (user message 2026-12-29): what I have to do, what I gave
            $own = in_array($cmd, StudentTodos::COMMANDS, true);
            if (!in_array($cmd, TeacherTodos::INNER, true)) {
                $DIC->tabs()->addTab('own', $plugin->txt('todo_tab_own'), $DIC->ctrl()->getLinkTarget($this, 'show'));
                $DIC->tabs()->addTab(TeacherTodos::SHOW, $plugin->txt('todo_tab_given'), $DIC->ctrl()->getLinkTarget($this, TeacherTodos::SHOW));
                $DIC->tabs()->activateTab($own ? 'own' : TeacherTodos::SHOW);
            }
            $content = $own ? (new StudentTodos($this, $plugin, true))->execute($cmd) : (new TeacherTodos($this, $plugin))->execute($cmd);
            $tpl->setHeaderActionMenu(HelpButtons::bar(HelpButtons::html($this, self::HELP, $plugin, [$own ? 'todo_tab_own' : 'todo_info'])));
            $tpl->setContent('<div class="xsa-todo">' . $content . '</div>');
        } else {
            $tpl->setContent('<div class="xsa-todo">' . (new StudentTodos($this, $plugin))->execute($cmd) . '</div>');
        }
        $tpl->printToStdout();
    }

    /** Message on the next page, then the list. Titles are escaped here. */
    public function back(string $type, string $text, string $cmd = 'show'): never
    {
        global $DIC;
        $DIC->ui()->mainTemplate()->setOnScreenMessage($type, Todo::e($text), true);
        $DIC->ctrl()->redirect($this, $cmd);
        exit;
    }
}
