<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use ILIAS\Filesystem\Stream\Streams;

/**
 * Letter templates taken from an ILIAS file object: the plugin keeps a copy
 * (resource storage) of one version and remembers the ref id; a newer
 * version is copied only on "Aktualisieren". The file object is never
 * changed.
 */
final class IliasTemplateSource
{
    public function __construct(private readonly \ILIAS\DI\Container $dic)
    {
    }

    /** Current version number of the file object; null if it is gone or not readable. */
    public function currentVersion(int $refId): ?int
    {
        if (!$this->usable($refId)) {
            return null;
        }
        return (new \ilObjFile($refId))->getVersion();
    }

    public function hasNewer(array $template): bool
    {
        if (($template['src_ref_id'] ?? 0) <= 0) {
            return false;
        }
        $version = $this->currentVersion((int) $template['src_ref_id']);
        return $version !== null && $version > (int) $template['src_version'];
    }

    /**
     * Copies the current version into the resource storage.
     *
     * @return array{rid: string, file_name: string, version: int}
     */
    public function copy(int $refId): array
    {
        return $this->copyFile($refId, static fn(string $name): bool => LetterTemplateRepository::isAllowedFileName($name));
    }

    /**
     * Copies the current version of any ILIAS file the user may read, if
     * its name passes the check (e.g. the sheets of the module "Abgaben").
     *
     * @param callable(string): bool $allowed
     * @return array{rid: string, file_name: string, version: int}
     */
    public function copyFile(int $refId, callable $allowed): array
    {
        if (!$this->usable($refId)) {
            throw new \RuntimeException('file not available');
        }
        $file = new \ilObjFile($refId);
        $irss = $this->dic->resourceStorage();
        $id = $irss->manage()->find($file->getResourceId());
        if ($id === null) {
            throw new \RuntimeException('file not available');
        }
        $name = $file->getFileName() !== '' ? $file->getFileName() : $file->getTitle();
        if (!$allowed($name)) {
            throw new \InvalidArgumentException('wrong type');
        }
        $bytes = (string) $irss->consume()->stream($id)->getStream()->getContents();
        $rid = $irss->manage()->stream(Streams::ofString($bytes), new ConfigStakeholder(), $name)->serialize();
        return ['rid' => $rid, 'file_name' => $name, 'version' => $file->getVersion()];
    }

    /**
     * Name and content of the current version of an ILIAS file the user may
     * read (e.g. a list to import); nothing is stored.
     *
     * @return array{name: string, bytes: string}
     */
    public function readFile(int $refId): array
    {
        if (!$this->usable($refId)) {
            throw new \RuntimeException('file not available');
        }
        $file = new \ilObjFile($refId);
        $irss = $this->dic->resourceStorage();
        $id = $irss->manage()->find($file->getResourceId());
        if ($id === null) {
            throw new \RuntimeException('file not available');
        }
        return [
            'name' => $file->getFileName() !== '' ? $file->getFileName() : $file->getTitle(),
            'bytes' => (string) $irss->consume()->stream($id)->getStream()->getContents(),
        ];
    }

    private function usable(int $refId): bool
    {
        return $refId > 0
            && \ilObject::_lookupType($refId, true) === 'file'
            && !\ilObject::_isInTrash($refId)
            && $this->dic->access()->checkAccess('read', '', $refId);
    }
}
