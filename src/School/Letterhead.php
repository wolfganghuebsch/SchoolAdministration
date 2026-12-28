<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;

/**
 * Word template for free letters (user decision 2026-12-27, "zentral in der
 * administration hinterlegen und jeder lehrer kann seine eigene version
 * hochladen"): the one of the school (Administration › General › Letter
 * details) and, per person, an own one that applies only to her, in all
 * her classes. Without an own one the school's is used.
 */
final class Letterhead
{
    /** Module and title in xsa_letter_template: so "Einstellungen sichern" takes the file along. */
    public const MODULE = 'letterhead';
    /** User preference: resource id of the own template. */
    public const PREF = 'xsa_letterhead';

    private ResourceFiles $files;
    private LetterTemplateRepository $school;

    public function __construct(\ilDBInterface $db, \ILIAS\ResourceStorage\Services $irss)
    {
        $this->files = new ResourceFiles($irss);
        $this->school = new LetterTemplateRepository($db, self::MODULE);
    }

    /** @return array{name: string, bytes: string}|null */
    public function school(): ?array
    {
        $row = $this->school->get($this->school->defaultId());
        return $row !== null && $this->files->exists($row['rid']) ? ['name' => $row['file_name'], 'bytes' => $this->files->getContent($row['rid'])] : null;
    }

    public function setSchool(string $rid, int $userId): void
    {
        $this->removeSchool();
        $this->school->add(self::MODULE, $rid, $this->files->getFileName($rid), $userId);
    }

    public function removeSchool(): void
    {
        foreach ($this->school->getAll() as $row) {
            $this->files->remove($row['rid']);
            $this->school->delete($row['id']);
        }
    }

    /** @return array{name: string, bytes: string}|null */
    public function own(int $userId): ?array
    {
        $rid = $this->ownRid($userId);
        return $this->files->exists($rid) ? ['name' => $this->files->getFileName($rid), 'bytes' => $this->files->getContent($rid)] : null;
    }

    public function setOwn(int $userId, string $rid): void
    {
        $old = $this->ownRid($userId);
        \ilObjUser::_writePref($userId, self::PREF, $rid);
        if ($old !== $rid) {
            $this->files->remove($old);
        }
    }

    public function removeOwn(int $userId): void
    {
        $this->files->remove($this->ownRid($userId));
        \ilObjUser::_writePref($userId, self::PREF, '');
    }

    /** @return array{name: string, bytes: string}|null the own template, else the school's */
    public function of(int $userId): ?array
    {
        return $this->own($userId) ?? $this->school();
    }

    private function ownRid(int $userId): string
    {
        return trim((string) \ilObjUser::_lookupPref($userId, self::PREF));
    }
}
