<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Grades\Gui;

use SchoolAdministration\Modules\Grades\Data\GradeQuery;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradeAccess;
use SchoolAdministration\School\SchoolAccess;
use SchoolAdministration\UI\Intro;

/** Shared helpers of the pages of a grade query. */
abstract class GradesPage
{
    protected \ILIAS\DI\Container $dic;
    protected \ILIAS\UI\Factory $ui;
    protected \ilCtrlInterface $ctrl;
    protected QueryRepository $repo;
    protected int $entryId;
    protected int $userId;

    public function __construct(
        protected readonly \ilSchoolAdministrationEntryGUI $gui,
        protected readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->repo = new QueryRepository($DIC->database());
        $this->entryId = $gui->getEntry()->id;
        $this->userId = (int) $DIC->user()->getId();
    }

    abstract public function execute(string $command): string;

    /** The query of the entry (made with the defaults if an old entry has none). */
    protected function query(): GradeQuery
    {
        $query = $this->repo->get($this->entryId);
        if ($query === null) {
            $query = \SchoolAdministration\Modules\Grades\GradesModule::newQuery($this->dic->database(), $this->entryId, $this->userId);
        }
        // the students always follow Verwaltung › Klassenstammdaten
        $class = \SchoolAdministration\Modules\Grades\StudentSync::run($this->dic->database(), $this->objId(), $this->entryId);
        if ($class !== '' && $class !== $query->classTitle) {
            $query->classTitle = $class;
            $this->repo->save($query);
        }
        return $query;
    }

    protected function access(GradeQuery $query): GradeAccess
    {
        return new GradeAccess($query, $this->repo->members($this->entryId), \SchoolAdministration\School\Staff::isLead($this->objId(), $this->gui->getRefId(), $this->userId));
    }

    /** Hub object id (Kollegium, class lists). */
    protected function objId(): int
    {
        return (int) \ilObject::_lookupObjId($this->gui->getRefId());
    }

    protected function intro(string $key): string
    {
        return Intro::html($this->plugin, $key);
    }

    protected function message(string $type, string $text, bool $keep = false): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage($type, $text, $keep);
    }

    protected function redirect(string $command): never
    {
        $this->ctrl->redirect($this->gui, $command);
        exit;
    }

    protected function render(mixed $component): string
    {
        return $this->dic->ui()->renderer()->render($component);
    }

    protected function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    protected function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function isPost(): bool
    {
        return strtoupper($this->dic->http()->request()->getMethod()) === 'POST';
    }

    /** "Nachname, Vorname" of an account. */
    protected function userName(int $usrId): string
    {
        $n = \ilObjUser::_lookupName($usrId);
        $name = trim(($n['lastname'] ?? '') . ', ' . ($n['firstname'] ?? ''), ', ');
        return $name !== '' ? $name : (string) \ilObjUser::_lookupLogin($usrId);
    }

    protected function studentName(array $student): string
    {
        return trim($student['last_name'] . ', ' . $student['first_name'], ', ');
    }
}
