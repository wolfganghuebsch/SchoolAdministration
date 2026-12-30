<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Transfer;

use ILIAS\Filesystem\Stream\Streams;
use SchoolAdministration\Config\ConfigStakeholder;
use SchoolAdministration\Config\ContainerCatalog;
use SchoolAdministration\Config\ResourceFiles;
use SchoolAdministration\Config\Settings;
use SchoolAdministration\Events\EventCalendar;
use SchoolAdministration\HelpChat\HelpChat;
use SchoolAdministration\Hub\GroupSetup;
use SchoolAdministration\Hub\Placement;
use SchoolAdministration\Letters\TemplateCleaner;
use SchoolAdministration\Todo\TodoGroups;

/**
 * Administration › System › "Einstellungen sichern" (user decision
 * 2026-12-17): all settings of the plugin administration as one ZIP
 * (settings.json + files/), and back. Never data of objects. Roles and
 * areas go by name (their numbers only exist on this server), Word
 * templates only cleaned. On import lists are matched by name: new ones
 * are added, existing ones updated, nothing is deleted.
 */
final class SettingsPackage
{
    public const FORMAT = 'xsa-settings';
    public const VERSION = 1;
    private const JSON = 'settings.json';
    /** Largest file in a package (bytes) */
    private const MAX_FILE = 20 * 1024 * 1024;
    private const MAX_JSON = 5 * 1024 * 1024;
    /** Files that need no cleaning; Word files are cleaned, the own Excel format of the class book has only placeholders, others (doc, odt) stay out of the export. */
    private const PLAIN_FILES = ['pdf', 'jpg', 'jpeg', 'png'];

    /** @var array<string, array<string, string>> table => column => ilDB type */
    private array $types = [];
    /** @var list<string> */
    private array $warnings = [];
    /** @var list<string> resources used by the running import */
    private array $created = [];
    /** @var array<string, string> table and path in the package => resource id */
    private array $stored = [];
    /** @var list<string> resources replaced by the running import (removed once it succeeded) */
    private array $obsolete = [];

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ILIAS\ResourceStorage\Services $irss,
        private readonly \ilPlugin $plugin,
        private readonly int $userId
    ) {
    }

    // ---------------------------------------------------------------------
    // Export
    // ---------------------------------------------------------------------

    /** @return string bytes of the ZIP */
    public function export(bool $contacts): string
    {
        $files = new ResourceFiles($this->irss);
        $zipFiles = [];
        $data = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'plugin' => $this->plugin->getVersion(),
            'created' => date('c'),
            'settings' => $this->exportSettings(),
            'roles' => $this->exportRoles(),
            'areas' => $this->exportAreas(),
            'places' => $this->exportPlaces(),
            'tables' => [],
        ];
        foreach (TransferSpec::tables() as $spec) {
            if (($spec['section'] === 'contacts' && !$contacts) || !$this->db->tableExists($spec['table'])) {
                continue;
            }
            $rows = [];
            foreach ($this->rows($spec) as $row) {
                foreach ($spec['user'] ?? [] as $column) {
                    $row[$column] = (int) $row[$column] > 0 ? (string) \ilObjUser::_lookupLogin((int) $row[$column]) : '';
                }
                foreach ($spec['owner'] ?? [] as $column) {
                    unset($row[$column]);
                }
                if (isset($spec['file'])) {
                    [$ridColumn, $nameColumn] = $spec['file'];
                    $rid = (string) ($row[$ridColumn] ?? '');
                    unset($row[$ridColumn]);
                    if ($rid !== '' && $files->exists($rid)) {
                        $name = $nameColumn !== null && (string) ($row[$nameColumn] ?? '') !== '' ? (string) $row[$nameColumn] : $files->getFileName($rid);
                        $content = $files->getContent($rid);
                        if (self::isDocx($content)) {
                            // Word keeps the last mail merge values (real names): only cleaned templates leave the plugin
                            $content = TemplateCleaner::clean($content);
                        } elseif (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), [...self::PLAIN_FILES, ...($spec['table'] === 'xsa_letter_template' ? ['xlsx'] : [])], true)) {
                            // cannot be cleaned (doc, odt): left out
                            $rows[] = $row;
                            continue;
                        }
                        $path = 'files/' . $spec['table'] . '_' . ($spec['id'] !== null ? $row[$spec['id']] : count($rows)) . '_'
                            . (preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'file');
                        $zipFiles[$path] = $content;
                        $row['__file'] = $path;
                        $row['__name'] = $name;
                    }
                }
                $rows[] = $row;
            }
            $data['tables'][$spec['table']] = $rows;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_set');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('zip');
        }
        $zip->addFromString(self::JSON, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($zipFiles as $path => $content) {
            $zip->addFromString($path, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }

    /** @return array<string, mixed> */
    private function exportSettings(): array
    {
        $result = [];
        $set = $this->db->queryF('SELECT keyword, value FROM settings WHERE module = %s', ['text'], [Settings::MODULE]);
        while ($row = $this->db->fetchAssoc($set)) {
            $key = (string) $row['keyword'];
            $value = (string) $row['value'];
            if (TransferSpec::skips($key)) {
                continue;
            }
            if (in_array($key, ['abs_roles_required', 'abs_roles_extra', 'blocked_roles'], true)) {
                $ids = json_decode($value, true);
                $result[$key] = ['__roles' => array_values(array_filter(array_map(
                    static fn($id): string => (string) \ilObject::_lookupTitle((int) $id),
                    is_array($ids) ? $ids : []
                )))];
            } elseif (str_starts_with($key, 'default_template_')) {
                $set2 = $this->db->queryF('SELECT module, title FROM xsa_letter_template WHERE id = %s', ['integer'], [(int) $value]);
                $template = $this->db->fetchAssoc($set2);
                if ($template) {
                    $result[$key] = ['__template' => [(string) $template['module'], (string) $template['title']]];
                }
            } elseif (preg_match('/^pr_levels_saved_(\d+)$/', $key, $m)) {
                $title = $this->formTitle((int) $m[1]);
                if ($title !== '') {
                    $result['pr_levels_saved_@' . $title] = $value;
                }
            } else {
                $result[$key] = $value;
            }
        }
        ksort($result);
        return $result;
    }

    /** @return array<string, list<string>> entity => role titles */
    private function exportRoles(): array
    {
        $result = [];
        $set = $this->db->query('SELECT entity, role_id FROM xsa_entity_role ORDER BY entity, role_id');
        while ($row = $this->db->fetchAssoc($set)) {
            $title = (string) \ilObject::_lookupTitle((int) $row['role_id']);
            if ($title !== '') {
                $result[(string) $row['entity']][] = $title;
            }
        }
        return $result;
    }

    /** @return array<string, list<array<string, mixed>>> table => rows with "ref" as [type, title] */
    private function exportAreas(): array
    {
        $result = [];
        foreach (self::areaTables() as $table) {
            if (!$this->db->tableExists($table)) {
                continue;
            }
            $set = $this->db->query('SELECT * FROM ' . $table);
            while ($row = $this->db->fetchAssoc($set)) {
                $objId = (int) \ilObject::_lookupObjId((int) $row['ref_id']);
                if ($objId === 0) {
                    continue;
                }
                $row['ref_id'] = [\ilObject::_lookupType($objId), \ilObject::_lookupTitle($objId)];
                $result[$table][] = $row;
            }
        }
        return $result;
    }

    /**
     * Folder of the objects, place of the groups for to-dos, where new objects
     * are made and the school calendar: their numbers only exist on this server, so they go by name.
     *
     * @return array<string, mixed>
     */
    private function exportPlaces(): array
    {
        $settings = new Settings();
        $name = static function (int $refId): ?array {
            $objId = $refId > 0 && !\ilObject::_isInTrash($refId) ? (int) \ilObject::_lookupObjId($refId) : 0;
            return $objId > 0 ? [\ilObject::_lookupType($objId), \ilObject::_lookupTitle($objId)] : null;
        };
        $result = ['placement' => Placement::instance()->current()];
        $folder = $name($settings->getInt(GroupSetup::SETTING_FOLDER));
        if ($folder !== null) {
            $result['folder'] = $folder;
        }
        $todo = $name(TodoGroups::area());
        if ($todo !== null) {
            $result['todo_area'] = $todo;
        }
        $manuals = array_values(array_filter(array_map($name, array_keys(HelpChat::chosenManuals()))));
        if ($manuals !== []) {
            $result['help_manuals'] = $manuals;
        }
        $public = EventCalendar::schoolPublic();
        $group = $name(EventCalendar::schoolRef());
        if ($public > 0) {
            $result['calendar'] = ['public', (string) (EventCalendar::publicCalendars()[$public] ?? '')];
        } elseif ($group !== null) {
            $result['calendar'] = $group;
        }
        return $result;
    }

    /** @return list<string> */
    private static function areaTables(): array
    {
        return ['xsa_entity_area', 'xsa_entity_home', 'xsa_module_group'];
    }

    // ---------------------------------------------------------------------
    // Import
    // ---------------------------------------------------------------------

    /**
     * The content of an uploaded package.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException not a settings package of this plugin
     */
    public static function read(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \InvalidArgumentException('zip');
        }
        $stat = $zip->statName(self::JSON);
        $json = is_array($stat) && (int) $stat['size'] <= self::MAX_JSON ? $zip->getFromName(self::JSON) : false;
        $zip->close();
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || (int) ($data['version'] ?? 0) < 1 || (int) $data['version'] > self::VERSION) {
            throw new \InvalidArgumentException('format');
        }
        return $data;
    }

    /**
     * What an import would do (write = false) or does (write = true, only
     * the chosen sections). Writing is all or nothing (one transaction);
     * files replaced are removed only after it succeeded.
     *
     * @param array<string, mixed> $data
     * @param list<string> $sections
     * @return array{sections: array<string, array{new: int, changed: int, same: int}>, warnings: list<string>}
     */
    public function run(array $data, string $zipPath, array $sections, bool $write): array
    {
        $this->warnings = [];
        $counts = array_fill_keys(TransferSpec::SECTIONS, ['new' => 0, 'changed' => 0, 'same' => 0]);
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \InvalidArgumentException('zip');
        }
        $files = new ResourceFiles($this->irss);
        $this->created = [];
        $this->stored = [];
        $this->obsolete = [];
        if ($write) {
            // the resource storage locks tables, which would end a transaction: the files come first
            $this->storeFiles($data, $sections, $zip);
            $this->transaction('START TRANSACTION');
        }
        try {
            /** @var array<string, array<int, int>> $maps table => old id => new id (negative: not on this server) */
            $maps = [];
            foreach (TransferSpec::tables() as $spec) {
                $rows = $data['tables'][$spec['table']] ?? null;
                if (is_array($rows) && $this->db->tableExists($spec['table'])) {
                    $this->importTable($spec, $rows, $maps, $counts, $zip, $files, $write, $write && in_array($spec['section'], $sections, true));
                }
            }
            $this->settings($data, $counts, $write && in_array('general', $sections, true));
            if ($write) {
                $this->transaction('COMMIT');
            }
        } catch (\Throwable $e) {
            if ($write) {
                $this->transaction('ROLLBACK');
                foreach ($this->stored as $rid) {
                    $files->remove($rid);
                }
            }
            $zip->close();
            throw $e;
        }
        $zip->close();
        // stored in advance, but the same file was there already
        foreach (array_diff($this->stored, $this->created) as $rid) {
            $files->remove($rid);
        }
        foreach ($this->obsolete as $rid) {
            $files->remove($rid);
        }
        return ['sections' => $counts, 'warnings' => array_values(array_unique($this->warnings))];
    }

    /**
     * @param array<string, mixed>                              $spec
     * @param array<mixed>                                      $incomingRows
     * @param array<string, array<int, int>>                    $maps
     * @param array<string, array{new: int, changed: int, same: int}> $counts
     */
    private function importTable(array $spec, array $incomingRows, array &$maps, array &$counts, \ZipArchive $zip, ResourceFiles $files, bool $write, bool $apply): void
    {
        $table = $spec['table'];
        $types = $this->types($table);
        $existing = [];
        foreach ($this->rows($spec) as $row) {
            // several rows may share a key (two templates with the same name): matched in their order
            $existing[RowMatch::key($row, $spec['key'])][] = $row;
        }
        $ridColumn = $spec['file'][0] ?? null;
        $unresolved = 0;
        foreach ($incomingRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $meta = ['file' => (string) ($row['__file'] ?? ''), 'name' => (string) ($row['__name'] ?? '')];
            $row = array_intersect_key($row, $types);
            if (array_filter($row, static fn($v): bool => $v !== null && !is_scalar($v)) !== []) {
                // a hand-edited file: lists where single values belong
                $this->warnings[] = $this->plugin->txt('tr_warn_damaged');
                continue;
            }
            $oldId = $spec['id'] !== null ? (int) ($row[$spec['id']] ?? 0) : 0;
            // a reference to a row that is not here (not on this server or its section not taken over) keeps the current value
            $keep = [];
            foreach ($spec['ref'] ?? [] as $column => $target) {
                $old = (int) ($row[$column] ?? 0);
                $new = $old === 0 ? 0 : ($maps[$target][$old] ?? null);
                if ($old !== 0 && ($new === null || ($write && $new < 0))) {
                    $keep[] = $column;
                    $unresolved += $new === null ? 1 : 0;
                    $new = 0;
                }
                $row[$column] = $new;
            }
            $keepJson = [];
            foreach ($spec['jsonRef'] ?? [] as $column => $target) {
                $list = json_decode((string) ($row[$column] ?? '[]'), true);
                $list = is_array($list) ? array_map('intval', $list) : [];
                $mapped = [];
                foreach ($list as $old) {
                    $new = $maps[$target][$old] ?? null;
                    if ($new !== null && ($new > 0 || !$write)) {
                        $mapped[] = $new;
                    }
                }
                // nothing found of a limited list: never "all" instead (an empty list means all)
                if ($list !== [] && $mapped === []) {
                    $keepJson[] = $column;
                }
                $row[$column] = (string) json_encode($mapped);
            }
            foreach ($spec['user'] ?? [] as $column) {
                $login = (string) ($row[$column] ?? '');
                $usrId = $login !== '' ? (int) \ilObjUser::_lookupId($login) : 0;
                if ($login !== '' && $usrId === 0) {
                    $this->warnings[] = sprintf($this->plugin->txt('tr_warn_user'), $login);
                }
                $row[$column] = $usrId;
            }
            foreach ($spec['owner'] ?? [] as $column) {
                if (isset($types[$column])) {
                    $row[$column] = $this->userId;
                }
            }
            foreach ($spec['reset'] ?? [] as $column => $value) {
                if (isset($types[$column])) {
                    $row[$column] = $value;
                }
            }
            $rowKey = RowMatch::key($row, $spec['key']);
            $match = isset($existing[$rowKey]) && $existing[$rowKey] !== [] ? array_shift($existing[$rowKey]) : null;
            foreach ($keep as $column) {
                $row[$column] = $match !== null && !in_array($column, $spec['key'], true) ? (int) ($match[$column] ?? 0) : 0;
            }
            foreach ($spec['jsonRef'] ?? [] as $column => $target) {
                $current = $match !== null ? json_decode((string) ($match[$column] ?? '[]'), true) : null;
                $current = is_array($current) ? array_map('intval', $current) : [];
                if (in_array($column, $keepJson, true)) {
                    if ($match === null) {
                        // a new row without any of its Bildungsgänge here: left out
                        $this->warnings[] = sprintf($this->plugin->txt('tr_warn_forms'), (string) ($row[$spec['key'][0]] ?? ''));
                        continue 2;
                    }
                    $row[$column] = (string) ($match[$column] ?? '[]');
                } elseif ($match !== null && $current === json_decode((string) $row[$column], true)) {
                    // the same ids written differently ("3" or 3)
                    $row[$column] = (string) ($match[$column] ?? '[]');
                }
            }
            // the file of the package (read from the ZIP, never trusted from the JSON)
            $content = null;
            if ($ridColumn !== null && $meta['file'] !== '') {
                $content = $this->zipFile($zip, $meta['file'], $meta['name'], $table);
            }
            if ($ridColumn !== null && $match === null && $content === null) {
                // a new template or sheet without its file: left out
                $this->warnings[] = sprintf($this->plugin->txt('tr_warn_file'), $meta['name'] !== '' ? $meta['name'] : (string) ($row[$spec['key'][count($spec['key']) - 1]] ?? ''));
                continue;
            }
            $ignore = array_merge(
                $spec['id'] !== null ? [$spec['id']] : [],
                $spec['owner'] ?? [],
                array_keys($spec['reset'] ?? []),
                ['created']
            );
            $status = RowMatch::status($row, $match, $ignore);
            if ($ridColumn !== null && $match !== null && $content !== null && $status === RowMatch::SAME) {
                $oldRid = (string) ($match[$ridColumn] ?? '');
                $old = $oldRid !== '' && $files->exists($oldRid) ? $files->getContent($oldRid) : null;
                if ($old !== null && self::isDocx($old)) {
                    // the file was cleaned for the export: compare with the cleaned file here
                    $old = TemplateCleaner::clean($old);
                }
                if ($old === null || self::contentHash($old) !== self::contentHash($content)) {
                    $status = RowMatch::CHANGED;
                }
            }
            $counts[$spec['section']][$status]++;
            $newId = $match !== null && $spec['id'] !== null ? (int) $match[$spec['id']] : -$oldId;
            if ($apply && $status !== RowMatch::SAME) {
                foreach ($spec['ref'] ?? [] as $column => $target) {
                    $row[$column] = max(0, (int) $row[$column]);
                }
                $oldRid = $ridColumn !== null && $match !== null ? (string) ($match[$ridColumn] ?? '') : '';
                if ($ridColumn !== null && $content !== null) {
                    $rid = $this->stored[$table . '|' . $meta['file']];
                    $this->created[] = $rid;
                    $row[$ridColumn] = $rid;
                }
                if ($match !== null) {
                    $this->update($table, $spec, $row, $match, $types);
                    if ($oldRid !== '' && isset($row[$ridColumn]) && $row[$ridColumn] !== $oldRid) {
                        $this->obsolete[] = $oldRid;
                    }
                } else {
                    $newId = $this->insert($table, $spec, $row, $types);
                }
            }
            if ($spec['id'] !== null && $oldId !== 0) {
                $maps[$table][$oldId] = $newId;
            }
        }
        if ($unresolved > 0 && ($apply || !$write)) {
            $this->warnings[] = sprintf($this->plugin->txt('tr_warn_unresolved'), $unresolved);
        }
    }

    /**
     * Every file of the sections taken over, before anything is written.
     *
     * @param array<string, mixed> $data
     * @param list<string> $sections
     */
    private function storeFiles(array $data, array $sections, \ZipArchive $zip): void
    {
        foreach (TransferSpec::tables() as $spec) {
            $rows = $data['tables'][$spec['table']] ?? null;
            if (!isset($spec['file']) || !is_array($rows) || !in_array($spec['section'], $sections, true) || !$this->db->tableExists($spec['table'])) {
                continue;
            }
            foreach ($rows as $row) {
                $path = is_array($row) ? (string) ($row['__file'] ?? '') : '';
                $name = is_array($row) ? (string) ($row['__name'] ?? '') : '';
                $key = $spec['table'] . '|' . $path;
                $content = $path === '' || isset($this->stored[$key]) ? null : $this->zipFile($zip, $path, $name, $spec['table']);
                if ($content !== null) {
                    // a hand-made package may bring uncleaned Word files: stored only cleaned
                    $content = self::isDocx($content) ? TemplateCleaner::clean($content) : $content;
                    $this->stored[$key] = $this->irss->manage()->stream(Streams::ofString($content), new ConfigStakeholder(), $name)->serialize();
                }
            }
        }
    }

    /**
     * All or nothing. The ILIAS methods for transactions only work with a
     * Galera cluster and refuse everywhere else, although InnoDB has them.
     */
    private function transaction(string $statement): void
    {
        if (!$this->db->supportsTransactions()) {
            $this->db->manipulate($statement);
            return;
        }
        match ($statement) {
            'COMMIT' => $this->db->commit(),
            'ROLLBACK' => $this->db->rollback(),
            default => $this->db->beginTransaction(),
        };
    }

    /** A file of the package as it is there: only allowed types, not too big. Null if missing or refused. */
    private function zipFile(\ZipArchive $zip, string $path, string $name, string $table): ?string
    {
        $allowed = $table === 'xsa_letter_template'
            ? \SchoolAdministration\Config\LetterTemplateRepository::isAllowedFileName($name) || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xlsx'
            : \SchoolAdministration\Modules\Submissions\Data\SheetRepository::allowed($name);
        $stat = $zip->statName($path);
        if (!$allowed || !is_array($stat) || (int) $stat['size'] > self::MAX_FILE) {
            return null;
        }
        $content = $zip->getFromName($path);
        if (!is_string($content) || $content === '') {
            return null;
        }
        return $content;
    }

    /** A Word file (docx) by its content, whatever its name. */
    public static function isDocx(string $bytes): bool
    {
        if (!str_starts_with($bytes, 'PK')) {
            return false;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_d');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $docx = false;
        if ($zip->open($tmp, \ZipArchive::RDONLY) === true) {
            $docx = $zip->locateName('word/document.xml') !== false;
            $zip->close();
        }
        @unlink($tmp);
        return $docx;
    }

    /** @param array<string, array{new: int, changed: int, same: int}> $counts */
    private function settings(array $data, array &$counts, bool $write): void
    {
        $settings = new Settings();
        foreach (is_array($data['settings'] ?? null) ? $data['settings'] : [] as $key => $value) {
            $key = (string) $key;
            $isRoles = false;
            if (TransferSpec::skips($key)) {
                continue;
            }
            if (is_array($value) && isset($value['__roles'])) {
                $ids = $this->roleIds((array) $value['__roles']);
                if ($ids === [] && (array) $value['__roles'] !== []) {
                    // none of the roles is here: the current ones stay (warning given)
                    continue;
                }
                sort($ids);
                $value = (string) json_encode($ids);
                $isRoles = true;
            } elseif (is_array($value) && isset($value['__template'])) {
                [$module, $title] = array_map('strval', (array) $value['__template']) + ['', ''];
                $set = $this->db->queryF('SELECT id FROM xsa_letter_template WHERE module = %s AND title = %s', ['text', 'text'], [$module, $title]);
                $row = $this->db->fetchAssoc($set);
                if (!$row) {
                    // the template comes with "Vorlagen und Zettel"; without it the default stays as it is
                    continue;
                }
                $value = (string) $row['id'];
            } elseif (str_starts_with($key, 'pr_levels_saved_@')) {
                $formId = $this->formId(substr($key, strlen('pr_levels_saved_@')));
                if ($formId === 0) {
                    continue;
                }
                $key = 'pr_levels_saved_' . $formId;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $value = (string) $value;
            $current = $settings->has($key) ? $settings->get($key) : null;
            if ($isRoles && $current !== null) {
                // the same roles in another order are the same
                $list = json_decode($current, true);
                $list = is_array($list) ? array_map('intval', $list) : [];
                sort($list);
                $current = (string) json_encode($list);
            }
            $status = $current === null ? 'new' : ($current === $value ? 'same' : 'changed');
            $counts['general'][$status]++;
            if ($write && $status !== 'same') {
                $settings->set($key, $value);
            }
        }
        $this->places(is_array($data['places'] ?? null) ? $data['places'] : [], $settings, $counts, $write);
        // roles: per group of persons the roles of the file that exist here
        foreach (is_array($data['roles'] ?? null) ? $data['roles'] : [] as $entity => $titles) {
            $ids = $this->roleIds((array) $titles);
            $current = [];
            $set = $this->db->queryF('SELECT role_id FROM xsa_entity_role WHERE entity = %s', ['text'], [(string) $entity]);
            while ($row = $this->db->fetchAssoc($set)) {
                $current[] = (int) $row['role_id'];
            }
            sort($ids);
            sort($current);
            $counts['general'][$current === [] ? 'new' : ($current === $ids ? 'same' : 'changed')]++;
            if ($write && $current !== $ids && $ids !== []) {
                $this->db->manipulateF('DELETE FROM xsa_entity_role WHERE entity = %s', ['text'], [(string) $entity]);
                foreach ($ids as $id) {
                    $this->db->insert('xsa_entity_role', ['entity' => ['text', (string) $entity], 'role_id' => ['integer', $id]]);
                }
            }
        }
        // areas: by type and title of the object, per group of persons; nothing else is touched
        foreach (is_array($data['areas'] ?? null) ? $data['areas'] : [] as $table => $rows) {
            if (!in_array($table, self::areaTables(), true) || !$this->db->tableExists($table) || !is_array($rows)) {
                continue;
            }
            $types = $this->types($table);
            $wanted = [];
            $incomplete = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !is_array($row['ref_id'] ?? null) || !is_scalar($row['entity'] ?? null)) {
                    continue;
                }
                $entity = (string) $row['entity'];
                [$type, $title] = array_map('strval', $row['ref_id']) + ['', ''];
                $refId = $this->refId($type, $title);
                if ($refId === 0) {
                    // one area of the group is not here: the group keeps its current areas
                    $incomplete[$entity] = true;
                    continue;
                }
                $row['ref_id'] = $refId;
                $wanted[$entity][] = array_filter(array_intersect_key($row, $types), 'is_scalar');
            }
            $normalize = static function (array $rows): array {
                $list = array_map(static fn(array $r): string => (string) json_encode(array_map('strval', $r)), $rows);
                sort($list);
                return $list;
            };
            foreach ($wanted as $entity => $entityRows) {
                if (isset($incomplete[$entity])) {
                    continue;
                }
                $current = [];
                $set = $this->db->queryF('SELECT * FROM ' . $table . ' WHERE entity = %s', ['text'], [(string) $entity]);
                while ($row = $this->db->fetchAssoc($set)) {
                    $current[] = array_intersect_key($row, $types);
                }
                $same = $normalize($entityRows) === $normalize($current);
                $counts['general'][$current === [] ? 'new' : ($same ? 'same' : 'changed')]++;
                if ($write && !$same) {
                    $this->db->manipulateF('DELETE FROM ' . $table . ' WHERE entity = %s', ['text'], [(string) $entity]);
                    foreach ($entityRows as $row) {
                        $values = [];
                        foreach ($row as $column => $value) {
                            $values[$column] = [$types[$column], $value];
                        }
                        $this->db->insert($table, $values);
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * What is not on this server keeps its current value (with a warning;
     * for the folder only if none is chosen here yet);
     * what the file does not name is not touched.
     *
     * @param array<mixed> $places
     * @param array<string, array{new: int, changed: int, same: int}> $counts
     */
    private function places(array $places, Settings $settings, array &$counts, bool $write): void
    {
        $count = static function (bool $isSet, bool $same) use (&$counts): void {
            $counts['general'][$same ? 'same' : ($isSet ? 'changed' : 'new')]++;
        };
        $placement = $places['placement'] ?? null;
        if (in_array($placement, [Placement::TAB, Placement::REPOSITORY, Placement::BOTH], true)) {
            $same = Placement::instance()->current() === $placement;
            $count(true, $same);
            if ($write && !$same) {
                Placement::instance()->save($placement);
            }
        }
        $named = static fn(mixed $value, array $types): bool => is_array($value) && in_array($value[0] ?? null, $types, true) && is_string($value[1] ?? null) && $value[1] !== '';
        $folder = $places['folder'] ?? null;
        if ($named($folder, ['cat'])) {
            $current = $settings->getInt(GroupSetup::SETTING_FOLDER);
            $chosen = $current > 0 && (new ContainerCatalog($this->db))->isCategory($current);
            // a folder chosen here stays if the one of the file is not clear: nothing to do, no warning
            if (!$chosen || count($this->refs('cat', $folder[1])) === 1) {
                $refId = $this->refId('cat', $folder[1], 'tr_warn_folder');
                if ($refId > 0) {
                    $count($current > 0, $current === $refId);
                    if ($write && $current !== $refId) {
                        $settings->set(GroupSetup::SETTING_FOLDER, (string) $refId);
                    }
                }
            }
        }
        $todo = $places['todo_area'] ?? null;
        if ($named($todo, TodoGroups::AREA_TYPES)) {
            $current = TodoGroups::area();
            $refId = $this->refId($todo[0], $todo[1], 'tr_warn_todo_area');
            if ($refId > 0) {
                $count($current > 0, $current === $refId);
                if ($write && $current !== $refId) {
                    $settings->set(TodoGroups::SETTING_AREA, (string) $refId);
                }
            }
        }
        // until 1.7.234 one learning module; those chosen here stay
        $chosen = HelpChat::manualRefs();
        foreach (is_array($places['help_manuals'] ?? null) ? $places['help_manuals'] : [$places['help_manual'] ?? null] as $manual) {
            $refId = $named($manual, ['lm']) ? $this->refId('lm', $manual[1], 'tr_warn_manual') : 0;
            if ($refId > 0) {
                $known = in_array($refId, $chosen, true);
                $count($known, $known);
                if ($write && !$known) {
                    $chosen[] = $refId;
                    HelpChat::chooseManuals($chosen);
                }
            }
        }
        $calendar = $places['calendar'] ?? null;
        if ($named($calendar, ['public', 'grp', 'crs'])) {
            $isPublic = $calendar[0] === 'public';
            if ($isPublic) {
                $found = array_keys(EventCalendar::publicCalendars(), $calendar[1], true);
            } else {
                $found = $this->refs($calendar[0], $calendar[1]);
            }
            if (count($found) !== 1) {
                $this->warnings[] = sprintf($this->plugin->txt($found === [] ? 'tr_warn_calendar' : 'tr_warn_calendar_many'), $calendar[1]);
                return;
            }
            $id = (int) $found[0];
            $current = $isPublic ? EventCalendar::schoolPublic() : EventCalendar::schoolRef();
            $count(EventCalendar::schoolPublic() > 0 || EventCalendar::schoolRef() > 0, $current === $id);
            if ($write && $current !== $id) {
                $settings->set(EventCalendar::SETTING_PUBLIC, $isPublic ? (string) $id : '0');
                $settings->set(EventCalendar::SETTING, $isPublic ? '0' : (string) $id);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(array $spec): array
    {
        $set = $this->db->query('SELECT * FROM ' . $spec['table'] . (isset($spec['where']) ? ' WHERE ' . $spec['where'] : '')
            . ($spec['id'] !== null ? ' ORDER BY ' . $spec['id'] : ''));
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return array<string, string> column => ilDB type */
    private function types(string $table): array
    {
        if (isset($this->types[$table])) {
            return $this->types[$table];
        }
        $types = [];
        $set = $this->db->query('SHOW COLUMNS FROM ' . $table);
        while ($row = $this->db->fetchAssoc($set)) {
            $sql = strtolower((string) ($row['Type'] ?? $row['type'] ?? ''));
            $field = (string) ($row['Field'] ?? $row['field'] ?? '');
            $types[$field] = match (true) {
                str_contains($sql, 'int') => 'integer',
                str_contains($sql, 'float') || str_contains($sql, 'double') || str_contains($sql, 'decimal') => 'float',
                $sql === 'date' => 'date',
                str_contains($sql, 'datetime') || str_contains($sql, 'timestamp') => 'timestamp',
                default => 'text',
            };
        }
        return $this->types[$table] = $types;
    }

    private function insert(string $table, array $spec, array $row, array $types): int
    {
        $id = 0;
        if ($spec['id'] !== null) {
            $id = (int) $this->db->nextId($table);
            $row[$spec['id']] = $id;
        }
        $values = [];
        foreach ($row as $column => $value) {
            $values[$column] = [$types[$column], $value];
        }
        $this->db->insert($table, $values);
        return $id;
    }

    private function update(string $table, array $spec, array $row, array $match, array $types): void
    {
        $where = [];
        if ($spec['id'] !== null) {
            $where[$spec['id']] = [$types[$spec['id']], $match[$spec['id']]];
            unset($row[$spec['id']]);
        } else {
            foreach ($spec['key'] as $column) {
                $where[$column] = [$types[$column], $match[$column]];
            }
        }
        $values = [];
        foreach ($row as $column => $value) {
            if (!isset($where[$column]) && $column !== 'created') {
                $values[$column] = [$types[$column], $value];
            }
        }
        if ($values !== []) {
            $this->db->update($table, $values, $where);
        }
    }

    /** @param list<mixed> $titles @return list<int> roles of this server with these titles (global first) */
    private function roleIds(array $titles): array
    {
        global $DIC;
        $review = $DIC->rbac()->review();
        $ids = [];
        foreach ($titles as $title) {
            $title = (string) $title;
            $found = array_map('intval', \ilObject::_getIdsForTitle($title, 'role'));
            $global = array_values(array_filter($found, static fn(int $id): bool => $review->isGlobalRole($id)));
            $pick = count($global) === 1 ? $global : (count($found) === 1 ? $found : []);
            if ($pick === []) {
                $this->warnings[] = sprintf($this->plugin->txt($found === [] ? 'tr_warn_role' : 'tr_warn_role_many'), $title);
                continue;
            }
            $ids[] = $pick[0];
        }
        return array_values(array_unique($ids));
    }

    /** @return list<int> places of the objects with this type and title, without the trash */
    private function refs(string $type, string $title): array
    {
        $refs = [];
        foreach (\ilObject::_getIdsForTitle($title, $type) as $objId) {
            foreach (\ilObject::_getAllReferences((int) $objId) as $refId) {
                if (!\ilObject::_isInTrash((int) $refId)) {
                    $refs[] = (int) $refId;
                }
            }
        }
        return $refs;
    }

    /** @param string $warning language key if it is not here; with "_many": several of them */
    private function refId(string $type, string $title, string $warning = 'tr_warn_area'): int
    {
        $refs = $this->refs($type, $title);
        if (count($refs) !== 1) {
            $this->warnings[] = sprintf($this->plugin->txt($refs === [] ? $warning : $warning . '_many'), $title);
            return 0;
        }
        return $refs[0];
    }

    /**
     * Hash of what is in a file: for a Word file (a ZIP) the files inside,
     * because the ZIP itself changes with every cleaning (time stamps).
     */
    public static function contentHash(string $bytes): string
    {
        if (!str_starts_with($bytes, "PK")) {
            return md5($bytes);
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_h');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $parts = [];
        if ($zip->open($tmp, \ZipArchive::RDONLY) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $parts[$name] = md5((string) $zip->getFromIndex($i));
            }
            $zip->close();
        }
        @unlink($tmp);
        if ($parts === []) {
            return md5($bytes);
        }
        ksort($parts);
        return md5((string) json_encode($parts));
    }

    private function formTitle(int $id): string
    {
        $set = $this->db->queryF('SELECT title FROM xsa_abs_school_form WHERE id = %s', ['integer'], [$id]);
        return (string) ($this->db->fetchAssoc($set)['title'] ?? '');
    }

    private function formId(string $title): int
    {
        $set = $this->db->queryF('SELECT id FROM xsa_abs_school_form WHERE title = %s', ['text'], [$title]);
        return (int) ($this->db->fetchAssoc($set)['id'] ?? 0);
    }
}
