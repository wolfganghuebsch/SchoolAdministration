<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Gui;

use SchoolAdministration\Modules\Absent\Data\ClassRepository;
use SchoolAdministration\Modules\Absent\Data\SchoolClass;
use SchoolAdministration\Modules\Absent\Data\StudentRepository;
use SchoolAdministration\Modules\Absent\Data\ExportProfile;

/** Helpers shared by the pages of an Absentismus class. */
abstract class AbsentPage
{
    protected \ILIAS\DI\Container $dic;
    protected \ILIAS\UI\Factory $ui;
    protected \ilCtrlInterface $ctrl;
    protected ClassRepository $classes;
    protected StudentRepository $students;
    protected int $entryId;

    public function __construct(
        protected readonly \ilSchoolAdministrationEntryGUI $gui,
        protected readonly \ilPlugin $plugin
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->ui = $DIC->ui()->factory();
        $this->ctrl = $DIC->ctrl();
        $this->classes = new ClassRepository($DIC->database());
        $this->students = new StudentRepository($DIC->database());
        $this->entryId = $gui->getEntry()->id;
    }

    abstract public function execute(string $command): string;

    protected function schoolClass(): SchoolClass
    {
        return \SchoolAdministration\Modules\Absent\StudentSync::schoolClass($this->dic->database(), $this->objId(), $this->entryId, (int) $this->dic->user()->getId());
    }

    /**
     * Field => column for the last upload (see StudentSync::columnMap).
     *
     * @return array<string, string|null>
     */
    protected function columnMap(SchoolClass $class, bool $withOwn = true): array
    {
        return \SchoolAdministration\Modules\Absent\StudentSync::columnMap($this->dic->database(), $this->objId(), $this->entryId, $class, $withOwn);
    }

    protected function profile(SchoolClass $class): ?ExportProfile
    {
        return \SchoolAdministration\Modules\Absent\StudentSync::profile($this->dic->database(), $this->objId(), $class);
    }

    protected function objId(): int
    {
        return (int) \ilObject::_lookupObjId($this->gui->getRefId());
    }

    protected function intro(string $key): string
    {
        return \SchoolAdministration\UI\Intro::html($this->plugin, $key);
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
}
