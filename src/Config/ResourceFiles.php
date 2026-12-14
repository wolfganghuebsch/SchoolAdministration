<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use ILIAS\ResourceStorage\Services as ResourceStorage;

/**
 * Helpers for files of the plugin configuration in the resource storage.
 */
final class ResourceFiles
{
    public function __construct(private readonly ResourceStorage $irss)
    {
    }

    public function exists(string $rid): bool
    {
        return $rid !== '' && $this->irss->manage()->find($rid) !== null;
    }

    public function getFileName(string $rid): string
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        return $id === null ? '' : $this->irss->manage()->getCurrentRevision($id)->getInformation()->getTitle();
    }

    public function getSrc(string $rid): string
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        return $id === null ? '' : $this->irss->consume()->src($id)->getSrc();
    }

    public function getContent(string $rid): string
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        return $id === null ? '' : (string) $this->irss->consume()->stream($id)->getStream()->getContents();
    }

    public function deliver(string $rid): void
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        if ($id !== null) {
            $this->irss->consume()->download($id)->run();
        }
    }

    /**
     * Applies the value of a file input: removes the old resource if it was
     * replaced or removed, returns the new identifier ('' if none).
     */
    public function replace(string $oldRid, mixed $inputValue): string
    {
        $values = is_array($inputValue) ? array_values(array_filter($inputValue, 'is_string')) : [];
        $newRid = (string) ($values[0] ?? '');
        if ($oldRid !== '' && $oldRid !== $newRid) {
            $this->remove($oldRid);
        }
        return $this->exists($newRid) ? $newRid : '';
    }

    public function remove(string $rid): void
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        if ($id !== null) {
            $this->irss->manage()->remove($id, new ConfigStakeholder());
        }
    }

    /** Copies a resource, e.g. the default template for a new object. */
    public function copy(string $rid): string
    {
        $id = $rid !== '' ? $this->irss->manage()->find($rid) : null;
        return $id === null ? '' : $this->irss->manage()->clone($id)->serialize();
    }
}
