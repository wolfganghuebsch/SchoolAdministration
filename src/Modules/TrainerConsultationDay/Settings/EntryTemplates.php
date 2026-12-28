<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\LetterTemplateRepository;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Modules\TrainerConsultationDay\TrainerConsultationDayModule;

/**
 * Letter templates of an entry: all school templates of the plugin
 * administration, the entry's own uploaded templates (files in the resource
 * storage) and ILIAS file objects (only the ref id is stored; the current
 * version of the file is read on use). Own templates and file links are
 * rows of xsa_tcd_template. Exactly one is active; without a choice the
 * default school template of the administration is chosen (new entries
 * start with it), else the first available one.
 *
 * Template: key ("school:<id>", "own:<id>", "file:<id>"), kind, id, title,
 * rid, file_name, created, ref_id, date (upload or last read), available.
 */
final class EntryTemplates
{
    public const SCHOOL = 'school';
    public const OWN = 'own';
    public const FILE = 'file';
    private const TABLE = 'xsa_tcd_template';

    public function __construct(
        private readonly int $entryId,
        private readonly \ilDBInterface $db,
        private readonly \ILIAS\ResourceStorage\Services $irss
    ) {
    }

    /** @return list<array<string, mixed>> school templates, then own ones and ILIAS files in the order they were added */
    public function getAll(): array
    {
        $files = $this->files();
        $all = [];
        foreach ((new LetterTemplateRepository($this->db, TrainerConsultationDayModule::ID))->getAll() as $t) {
            if ($files->exists($t['rid'])) {
                $all[] = ['key' => self::SCHOOL . ':' . $t['id'], 'kind' => self::SCHOOL, 'ref_id' => 0, 'date' => $t['created'], 'available' => true] + $t;
            }
        }
        $set = $this->db->queryF(
            'SELECT id, title, rid, created, file_ref_id, last_read FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY id',
            ['integer'],
            [$this->entryId]
        );
        while ($row = $this->db->fetchAssoc($set)) {
            $refId = (int) ($row['file_ref_id'] ?? 0);
            if ($refId > 0) {
                $available = self::isFileObject($refId);
                $fileName = $available ? self::fileObjectName($refId) : '–';
                $title = (string) $row['title'] !== '' ? (string) $row['title']
                    : ($available ? \ilObject::_lookupTitle(\ilObject::_lookupObjId($refId)) : $fileName);
                $all[] = [
                    'key' => self::FILE . ':' . (int) $row['id'],
                    'kind' => self::FILE,
                    'id' => (int) $row['id'],
                    'title' => $title,
                    'rid' => '',
                    'file_name' => $fileName,
                    'created' => (int) $row['created'],
                    'ref_id' => $refId,
                    'date' => (int) $row['last_read'] ?: (int) $row['created'],
                    'available' => $available,
                ];
                continue;
            }
            $rid = (string) $row['rid'];
            if (!$files->exists($rid)) {
                continue;
            }
            $fileName = $files->getFileName($rid);
            $all[] = [
                'key' => self::OWN . ':' . (int) $row['id'],
                'kind' => self::OWN,
                'id' => (int) $row['id'],
                'title' => (string) $row['title'] !== '' ? (string) $row['title'] : $fileName,
                'rid' => $rid,
                'file_name' => $fileName,
                'created' => (int) $row['created'],
                'ref_id' => 0,
                'date' => (int) $row['created'],
                'available' => true,
            ];
        }
        return $all;
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        foreach ($this->getAll() as $t) {
            if ($t['key'] === $key) {
                return $t;
            }
        }
        return null;
    }

    /** Setting: id of the default template for parents; without it a day for parents starts without a template. */
    public const PARENTS_SETTING = LetterTemplateRepository::DEFAULT_SETTING . TrainerConsultationDayModule::ID . Audience::TEXT_SUFFIX;

    /** Key of the default school template of the administration ('' if there is none). */
    public function defaultKey(): string
    {
        if ($this->forParents()) {
            $id = (new Settings())->getInt(self::PARENTS_SETTING);
            return $id > 0 ? self::SCHOOL . ':' . $id : '';
        }
        $id = (new LetterTemplateRepository($this->db, TrainerConsultationDayModule::ID))->defaultId();
        return $id > 0 ? self::SCHOOL . ':' . $id : '';
    }

    /**
     * The active template. Without a choice (new entry) or if the chosen one
     * was deleted: the default school template, which is then stored as the
     * choice (a later change of the default does not change this entry);
     * else the first available one (a day for parents: only its own ones, the
     * templates of the administration are written for companies).
     */
    public function getSelected(): ?array
    {
        $all = $this->getAll();
        $key = $this->settings()->get($this->entryId)->templateSel;
        foreach ($all as $t) {
            if ($t['key'] === $key) {
                return $t;
            }
        }
        $default = $this->defaultKey();
        foreach ($all as $t) {
            if ($default !== '' && $t['key'] === $default && $t['available']) {
                $this->select($default);
                return $t;
            }
        }
        foreach ($all as $t) {
            if ($t['available'] && ($t['kind'] !== self::SCHOOL || !$this->forParents())) {
                return $t;
            }
        }
        return null;
    }

    public function select(string $key): bool
    {
        if ($this->get($key) === null) {
            return false;
        }
        $s = $this->settings()->get($this->entryId);
        $s->templateSel = $key;
        $this->settings()->save($s);
        return true;
    }

    /** Stores an uploaded (e.g. locally edited) file as own template and chooses it. */
    public function addOwn(\ILIAS\FileUpload\DTO\UploadResult $result, string $title): string
    {
        $rid = $this->irss->manage()->upload($result, new ConfigStakeholder())->serialize();
        $id = $this->insert($this->entryId, $title, $rid);
        $key = self::OWN . ':' . $id;
        $this->select($key);
        return $key;
    }

    /** Adds a link to an ILIAS file object (only its ref id) and makes it active. */
    public function addFile(int $refId): string
    {
        $id = $this->insert($this->entryId, '', '', $refId);
        $key = self::FILE . ':' . $id;
        $this->select($key);
        return $key;
    }

    /** Notes that the current version of an ILIAS file was read again. */
    public function touch(int $id): void
    {
        $this->db->update(
            self::TABLE,
            ['last_read' => ['integer', time()]],
            ['id' => ['integer', $id], 'entry_id' => ['integer', $this->entryId]]
        );
    }

    /** Deletes an own template (with its file) or the link to an ILIAS file (the file stays). */
    public function deleteOwn(int $id): bool
    {
        $set = $this->db->queryF('SELECT rid FROM ' . self::TABLE . ' WHERE id = %s AND entry_id = %s', ['integer', 'integer'], [$id, $this->entryId]);
        $row = $this->db->fetchAssoc($set);
        if (!$row) {
            return false;
        }
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [$id]);
        if ((string) $row['rid'] !== '') {
            $this->files()->remove((string) $row['rid']);
        }
        return true;
    }

    /** Bytes of the template; for ILIAS files the current version (read permission needed). */
    public function getContent(array $template): string
    {
        if ($template['kind'] !== self::FILE) {
            return $this->files()->getContent($template['rid']);
        }
        $id = $this->fileResource((int) $template['ref_id']);
        return (string) $this->irss->consume()->stream($id)->getStream()->getContents();
    }

    public function deliver(array $template): void
    {
        if ($template['kind'] !== self::FILE) {
            $this->files()->deliver($template['rid']);
            return;
        }
        $this->irss->consume()->download($this->fileResource((int) $template['ref_id']))->run();
    }

    public static function isFileObject(int $refId): bool
    {
        return $refId > 0 && \ilObject::_lookupType($refId, true) === 'file' && !\ilObject::_isInTrash($refId);
    }

    private static function fileObjectName(int $refId): string
    {
        $file = new \ilObjFile($refId);
        return $file->getFileName() !== '' ? $file->getFileName() : $file->getTitle();
    }

    /** Resource of the current version of an ILIAS file object the user may read. */
    private function fileResource(int $refId): \ILIAS\ResourceStorage\Identification\ResourceIdentification
    {
        global $DIC;
        if (!self::isFileObject($refId)) {
            throw new \RuntimeException('file_missing');
        }
        if (!$DIC->access()->checkAccess('read', '', $refId)) {
            throw new \RuntimeException('permission_denied');
        }
        $id = $this->irss->manage()->find((new \ilObjFile($refId))->getResourceId());
        if ($id === null) {
            throw new \RuntimeException('file_missing');
        }
        return $id;
    }

    public function deleteAll(): void
    {
        $set = $this->db->queryF('SELECT id FROM ' . self::TABLE . ' WHERE entry_id = %s', ['integer'], [$this->entryId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $this->deleteOwn((int) $row['id']);
        }
    }

    /** Copies own templates and the choice into another entry; returns the choice for the copy. */
    public function copyTo(int $toEntryId): string
    {
        $selected = $this->settings()->get($this->entryId)->templateSel;
        $newSel = str_starts_with($selected, self::SCHOOL . ':') ? $selected : '';
        $set = $this->db->queryF('SELECT id, title, rid, file_ref_id FROM ' . self::TABLE . ' WHERE entry_id = %s ORDER BY id', ['integer'], [$this->entryId]);
        while ($row = $this->db->fetchAssoc($set)) {
            $refId = (int) ($row['file_ref_id'] ?? 0);
            if ($refId > 0) {
                $id = $this->insert($toEntryId, (string) $row['title'], '', $refId);
                if ($selected === self::FILE . ':' . (int) $row['id']) {
                    $newSel = self::FILE . ':' . $id;
                }
                continue;
            }
            if (!$this->files()->exists((string) $row['rid'])) {
                continue;
            }
            $id = $this->insert($toEntryId, (string) $row['title'], $this->files()->copy((string) $row['rid']));
            if ($selected === self::OWN . ':' . (int) $row['id']) {
                $newSel = self::OWN . ':' . $id;
            }
        }
        return $newSel;
    }

    private function insert(int $entryId, string $title, string $rid, int $fileRefId = 0): int
    {
        $id = $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', $id],
            'entry_id' => ['integer', $entryId],
            'title' => ['text', mb_substr($title, 0, 255)],
            'rid' => ['text', $rid],
            'created' => ['integer', time()],
            'file_ref_id' => ['integer', $fileRefId],
            'last_read' => ['integer', $fileRefId > 0 ? time() : 0],
        ]);
        return $id;
    }

    private function files(): ResourceFiles
    {
        return new ResourceFiles($this->irss);
    }

    private function forParents(): bool
    {
        return $this->settings()->get($this->entryId)->forParents();
    }

    private function settings(): DaySettingsRepository
    {
        return new DaySettingsRepository($this->db);
    }
}
