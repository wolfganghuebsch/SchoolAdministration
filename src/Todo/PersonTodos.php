<?php

declare(strict_types=1);

namespace SchoolAdministration\Todo;

use SchoolAdministration\Calendar\CalendarItem;
use SchoolAdministration\Calendar\CalendarSync;
use SchoolAdministration\Config\Entity;
use SchoolAdministration\Config\EntityRoleRepository;
use SchoolAdministration\Modules\ClassBook\Gui\Material;

/**
 * To-dos for one person (user message 2026-12-29, "ein todo für einen
 * einzelnen user, sofern man lehrer ist"). An assignment of an exercise is seen
 * by the whole group, also in its calendar, so these are only in the plugin:
 * nobody but the giver and the person knows of them. They stand in the
 * list "To-dos" and in the personal calendar, not in the core block "To-Dos".
 */
final class PersonTodos
{
    private readonly TodoRepository $repo;

    public function __construct(private readonly \ilDBInterface $db, private readonly \ilPlugin $plugin)
    {
        $this->repo = new TodoRepository($db);
    }

    /**
     * Teachers, students and other people of the school; never the accounts of
     * parents and companies.
     *
     * @param list<int|string> $userIds
     * @return list<int>
     */
    public static function allowed(\ilDBInterface $db, array $userIds): array
    {
        global $DIC;
        $roles = new EntityRoleRepository($db);
        $externals = array_values(array_unique([...$roles->getRoles(Entity::PARENTS), ...$roles->getRoles(Entity::COMPANIES)]));
        return array_values(array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0 && $id !== ANONYMOUS_USER_ID
            && ($externals === [] || !$DIC->rbac()->review()->isAssignedToAtLeastOneGivenRole($id, $externals))));
    }

    /**
     * People whose name fits. The core search is asked without its setting
     * which fields are searchable: on many installations last names are not,
     * and then only logins are found. The e-mail address is left out.
     *
     * @return array{items: list<array{value: string, label: string, id: int}>, hasMoreResults: bool}
     */
    public static function suggest(\ilDBInterface $db, string $term): array
    {
        $search = new \ilUserAutoComplete();
        $search->setSearchFields(['login', 'firstname', 'lastname']);
        $search->setResultField('login');
        $search->enableFieldSearchableCheck(false);
        $search->setPrivacyMode(\ilUserAutoComplete::PRIVACY_MODE_IGNORE_USER_SETTING);
        $search->setMoreLinkAvailable(false);
        $search->addUserAccessFilterCallable(static fn(array $ids): array => array_values(array_filter(self::allowed($db, $ids), \ilObjUser::_lookupActive(...))));
        $found = json_decode($search->getList($term), true);
        $items = [];
        foreach (is_array($found) ? (array) ($found['items'] ?? []) : [] as $item) {
            $name = \ilObjUser::_lookupName((int) $item['id']);
            $items[] = ['value' => (string) $item['value'], 'label' => $name['lastname'] . ', ' . $name['firstname'] . ' [' . $name['login'] . ']', 'id' => (int) $item['id']];
        }
        return ['items' => $items, 'hasMoreResults' => false];
    }

    /**
     * The people typed in, by login as the field fills it in.
     *
     * @param list<string> $logins
     * @return array{ids: list<int>, unknown: list<string>}
     */
    public static function find(\ilDBInterface $db, array $logins): array
    {
        $ids = [];
        $unknown = [];
        foreach (array_unique(array_filter(array_map('trim', $logins), static fn(string $l): bool => $l !== '')) as $login) {
            $id = (int) \ilObjUser::_lookupId($login);
            if ($id > 0 && \ilObjUser::_lookupActive($id) && self::allowed($db, [$id]) !== []) {
                $ids[] = $id;
            } else {
                $unknown[] = $login;
            }
        }
        return ['ids' => array_values(array_unique($ids)), 'unknown' => $unknown];
    }

    public function give(int $usrId, string $title, string $due, int $refId, int $subId, int $userId, bool $remind): void
    {
        $this->repo->save(new Todo(0, 0, Todo::clean($title), $due, $refId, $subId, $refId > 0 ? Material::currentTitle($refId, $subId) : '', 0, true, $userId, $usrId, 0, $remind));
        $this->calendar();
    }

    /** A tick stays. */
    public function change(Todo $todo, string $title, string $due, int $refId, int $subId, bool $remind): void
    {
        $this->repo->save(new Todo($todo->id, 0, Todo::clean($title), $due, $refId, $subId, $refId > 0 ? Material::currentTitle($refId, $subId) : '', 0, true, $todo->createdBy, $todo->usrId, $todo->done, $remind));
        $this->calendar();
    }

    public function delete(Todo $todo): void
    {
        $this->repo->delete($todo->id);
        $this->calendar();
    }

    public function tick(int $id, int $userId, bool $done): void
    {
        $this->repo->setDone($id, $userId, $done);
        $this->calendar();
    }

    public static function name(int $usrId): string
    {
        return trim(\ilObjUser::_lookupFullname($usrId));
    }

    /** Hourly: without the ones of deleted accounts, and with appointments that got lost. */
    public function tidyUp(): void
    {
        foreach ($this->repo->ofPersons() as $todo) {
            if (!\ilObject::_exists($todo->usrId, false, 'usr')) {
                $this->repo->delete($todo->id);
            }
        }
        $this->calendar(true);
    }

    /** Open ones in the personal calendar; done ones go, like everything in it. */
    private function calendar(bool $repair = false): void
    {
        $items = [];
        foreach ($this->repo->ofPersons() as $todo) {
            if ($todo->done === 0) {
                $items[] = new CalendarItem($todo->usrId, 'todo:' . $todo->id, $todo->title, $todo->due, '', sprintf($this->plugin->txt('todo_from'), self::name($todo->createdBy)));
            }
        }
        try {
            (new CalendarSync($this->db, $this->plugin))->syncTodos($items, $repair);
        } catch (\Throwable) {
            // the calendar never breaks a page; the cron job tries again
        }
    }
}
