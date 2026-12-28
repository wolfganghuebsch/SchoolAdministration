<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * School letter templates of one module, uploaded in the plugin
 * administration (Modules › <module> › Letter templates; table
 * xsa_letter_template, column module). Every entry of the module offers
 * all of them plus its own templates. Exactly one per module is the
 * default (plugin setting "default_template_<module>"; without a valid
 * setting the first uploaded one): new entries start with it.
 */
final class LetterTemplateRepository
{
    private const TABLE = 'xsa_letter_template';
    /** Plugin setting prefix: id of the default template of a module. */
    public const DEFAULT_SETTING = 'default_template_';

    public const SUFFIXES = ['odt', 'docx'];
    public const MIME_TYPES = [
        'application/vnd.oasis.opendocument.text',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly string $module
    ) {
    }

    public static function defaultSetting(string $module): string
    {
        return self::DEFAULT_SETTING . $module;
    }

    /** @return list<array{id: int, title: string, rid: string, file_name: string, created: int, src_ref_id: int, src_version: int}> */
    public function getAll(): array
    {
        $set = $this->db->queryF(
            'SELECT id, title, rid, file_name, created, src_ref_id, src_version FROM ' . self::TABLE . ' WHERE module = %s ORDER BY title, id',
            ['text'],
            [$this->module]
        );
        $all = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $all[] = $this->toArray($row);
        }
        return $all;
    }

    /** @return array{id: int, title: string, rid: string, file_name: string, created: int}|null */
    public function get(int $id): ?array
    {
        $set = $this->db->queryF(
            'SELECT id, title, rid, file_name, created, src_ref_id, src_version FROM ' . self::TABLE . ' WHERE id = %s AND module = %s',
            ['integer', 'text'],
            [$id, $this->module]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toArray($row) : null;
    }

    /** $srcRefId/$srcVersion: the template is a copy of that version of an ILIAS file object. */
    public function add(string $title, string $rid, string $fileName, int $ownerId, int $srcRefId = 0, int $srcVersion = 0): int
    {
        $id = $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, [
            'id' => ['integer', $id],
            'module' => ['text', $this->module],
            'title' => ['text', $title],
            'rid' => ['text', $rid],
            'file_name' => ['text', $fileName],
            'created' => ['integer', time()],
            'owner' => ['integer', $ownerId],
            'src_ref_id' => ['integer', $srcRefId],
            'src_version' => ['integer', $srcVersion],
        ]);
        return $id;
    }

    /** A newer copy of the ILIAS file (the caller removes the old resource). */
    public function replaceFile(int $id, string $rid, string $fileName, int $srcVersion): void
    {
        $this->db->update(self::TABLE, [
            'rid' => ['text', $rid],
            'file_name' => ['text', $fileName],
            'src_version' => ['integer', $srcVersion],
        ], ['id' => ['integer', $id], 'module' => ['text', $this->module]]);
    }

    /** The template is no longer a copy of an ILIAS file ("Aktualisieren" no longer applies). */
    public function unlinkSource(int $id): void
    {
        $this->db->update(self::TABLE, [
            'src_ref_id' => ['integer', 0],
            'src_version' => ['integer', 0],
        ], ['id' => ['integer', $id], 'module' => ['text', $this->module]]);
    }

    /** Id of the default template: the one set, else the first uploaded; 0 if there is none. */
    public function defaultId(): int
    {
        return self::chooseDefault((int) (new Settings())->get(self::defaultSetting($this->module)), array_column($this->getAll(), 'id'));
    }

    public function setDefault(int $id): void
    {
        (new Settings())->set(self::defaultSetting($this->module), (string) $id);
    }

    /**
     * The set id if it still exists, else the first uploaded (lowest id); 0 without templates.
     *
     * @param list<int> $ids
     */
    public static function chooseDefault(int $setId, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        return in_array($setId, $ids, true) ? $setId : min($ids);
    }

    public function delete(int $id): void
    {
        $this->db->manipulateF(
            'DELETE FROM ' . self::TABLE . ' WHERE id = %s AND module = %s',
            ['integer', 'text'],
            [$id, $this->module]
        );
    }

    public static function isAllowedFileName(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::SUFFIXES, true);
    }

    private function toArray(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'rid' => (string) $row['rid'],
            'file_name' => (string) ($row['file_name'] ?? ''),
            'created' => (int) ($row['created'] ?? 0),
            'src_ref_id' => (int) ($row['src_ref_id'] ?? 0),
            'src_version' => (int) ($row['src_version'] ?? 0),
        ];
    }
}
