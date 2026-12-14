<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\ColumnMatcher;
use SchoolAdministration\Import\FieldMapping;
use SchoolAdministration\Import\Table;
use SchoolAdministration\Recipients\Trainee;

/**
 * Stores the data sources of an entry and their rows. Only the parsed
 * table is kept; uploaded files are not stored, ILIAS file objects only
 * by their ref id.
 *
 * All files of an entry form one data set: the first file (oldest) sets
 * the columns, files with other columns are kept but not merged until
 * they match. One field mapping per entry applies by column name.
 */
final class SourceRepository
{
    private const FIELDS = 's.id, s.entry_id, s.title, s.header_json, s.created, s.origin, s.file_ref_id, s.read_options, s.last_read';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @param array{sheet?: string, delimiter?: string} $options */
    public function create(
        int $entryId,
        string $title,
        Table $table,
        string $origin = Source::UPLOAD,
        int $fileRefId = 0,
        array $options = []
    ): int {
        $id = $this->db->nextId('xsa_tcd_source');
        $this->db->insert('xsa_tcd_source', [
            'id' => ['integer', $id],
            'entry_id' => ['integer', $entryId],
            'title' => ['text', mb_substr($title, 0, 255)],
            'header_json' => ['clob', json_encode($table->header, JSON_THROW_ON_ERROR)],
            'created' => ['integer', time()],
            'origin' => ['text', $origin],
            'file_ref_id' => ['integer', $fileRefId],
            'read_options' => ['text', json_encode($options, JSON_THROW_ON_ERROR)],
            'last_read' => ['integer', time()],
        ]);
        $this->insertRows($id, $table);
        $this->ensureMapping($entryId);
        return $id;
    }

    /**
     * Cleans numbers of older versions ("12345.000") in the stored rows of
     * all sources of the entry (see OldNumbers), together with the
     * corrections that refer to them and the letter keys of accounts and
     * codes (else they would no longer match their letter).
     *
     * @return int number of cleaned cells
     */
    public function cleanOldNumbers(int $entryId): int
    {
        $count = 0;
        foreach ($this->getByEntry($entryId) as $source) {
            if (OldNumbers::isTextFile($source->title)) {
                continue;
            }
            $set = $this->db->queryF('SELECT id, data_json FROM xsa_tcd_row WHERE source_id = %s ORDER BY row_no', ['integer'], [$source->id]);
            $ids = [];
            $rows = [];
            while ($row = $this->db->fetchAssoc($set)) {
                $ids[] = (int) $row['id'];
                $rows[] = array_map('strval', json_decode((string) $row['data_json'], true, 512, JSON_THROW_ON_ERROR));
            }
            $columns = OldNumbers::columns($rows);
            if ($columns === []) {
                continue;
            }
            [$cleaned, $changed] = OldNumbers::cleanRows($rows, $columns);
            foreach ($cleaned as $i => $cells) {
                if ($cells !== $rows[$i]) {
                    $this->db->update('xsa_tcd_row', [
                        'data_json' => ['clob', json_encode($cells, JSON_THROW_ON_ERROR)],
                    ], ['id' => ['integer', $ids[$i]]]);
                }
            }
            $names = array_values(array_filter(array_map(static fn(int $i) => $source->header[$i] ?? null, $columns), 'is_string'));
            $this->cleanOverrides($source->id, $names);
            $count += $changed;
        }
        if ($count > 0) {
            $this->cleanKeys('xsa_account', $entryId);
            $this->cleanKeys('xsa_tcd_reg_code', $entryId);
        }
        return $count;
    }

    /** @param list<string> $columns */
    private function cleanOverrides(int $sourceId, array $columns): void
    {
        if ($columns === []) {
            return;
        }
        $set = $this->db->queryF(
            'SELECT id, original FROM xsa_tcd_override WHERE source_id = %s AND ' . $this->db->in('column_name', $columns, false, 'text'),
            ['integer'],
            [$sourceId]
        );
        while ($row = $this->db->fetchAssoc($set)) {
            $original = (string) ($row['original'] ?? '');
            if (OldNumbers::isOld($original)) {
                $this->db->update('xsa_tcd_override', ['original' => ['text', OldNumbers::clean($original)]], ['id' => ['integer', (int) $row['id']]]);
            }
        }
    }

    /** Letter keys "12345.000" => "12345", unless the clean key is taken already. */
    private function cleanKeys(string $table, int $entryId): void
    {
        $set = $this->db->queryF('SELECT recipient_key FROM ' . $table . ' WHERE entry_id = %s', ['integer'], [$entryId]);
        $keys = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $keys[(string) $row['recipient_key']] = true;
        }
        foreach (array_keys($keys) as $key) {
            $key = (string) $key;
            $clean = OldNumbers::clean($key);
            if ($clean !== $key && !isset($keys[$clean])) {
                $this->db->manipulateF(
                    'UPDATE ' . $table . ' SET recipient_key = %s WHERE entry_id = %s AND recipient_key = %s',
                    ['text', 'integer', 'text'],
                    [$clean, $entryId, $key]
                );
                $keys[$clean] = true;
            }
        }
    }

    /**
     * ILIAS files changed after they were read last (new version or
     * other change of the file object).
     *
     * @return list<Source>
     */
    public function changedFiles(int $entryId): array
    {
        $changed = [];
        foreach ($this->getByEntry($entryId) as $source) {
            if (!$source->isRepositoryFile() || \ilObject::_isInTrash($source->fileRefId)) {
                continue;
            }
            $update = strtotime((string) \ilObject::_lookupLastUpdate(\ilObject::_lookupObjId($source->fileRefId)));
            if ($update !== false && $update > ($source->lastRead ?: $source->created)) {
                $changed[] = $source;
            }
        }
        return $changed;
    }

    /** Replaces the rows of a source with a newly read table (re-read of an ILIAS file). */
    public function replaceTable(Source $source, Table $table): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_row WHERE source_id = %s', ['integer'], [$source->id]);
        $this->db->update('xsa_tcd_source', [
            'header_json' => ['clob', json_encode($table->header, JSON_THROW_ON_ERROR)],
            'last_read' => ['integer', time()],
        ], ['id' => ['integer', $source->id]]);
        $this->insertRows($source->id, $table);
        $this->ensureMapping($source->entryId);
    }

    /** @return list<Source> oldest first */
    public function getByEntry(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT ' . self::FIELDS . ', '
            . '(SELECT COUNT(*) FROM xsa_tcd_row r WHERE r.source_id = s.id) row_count '
            . 'FROM xsa_tcd_source s WHERE s.entry_id = %s ORDER BY s.id',
            ['integer'],
            [$entryId]
        );
        $sources = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $sources[] = $this->toSource($row);
        }
        return $sources;
    }

    public function get(int $id, int $entryId): ?Source
    {
        $set = $this->db->queryF(
            'SELECT ' . self::FIELDS . ', 0 row_count FROM xsa_tcd_source s WHERE s.id = %s AND s.entry_id = %s',
            ['integer', 'integer'],
            [$id, $entryId]
        );
        $row = $this->db->fetchAssoc($set);
        return $row ? $this->toSource($row) : null;
    }

    public function delete(int $id): void
    {
        (new CheckRepository($this->db))->deleteSource($id);
        $this->db->manipulateF('DELETE FROM xsa_tcd_row WHERE source_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM xsa_tcd_mapping WHERE source_id = %s', ['integer'], [$id]);
        $this->db->manipulateF('DELETE FROM xsa_tcd_source WHERE id = %s', ['integer'], [$id]);
    }

    /** Deletes the data (personal data); the field mapping (column names only) stays. */
    public function deleteByEntry(int $entryId): void
    {
        foreach ($this->getByEntry($entryId) as $source) {
            $this->delete($source->id);
        }
    }

    /** Row is used for letters. */
    public const ROW_USED = 0;
    /** Row has no value in the columns used by the letters (skipped). */
    public const ROW_EMPTY = 1;
    /** Row ignored by the user ("ignore whole row"). */
    public const ROW_IGNORED = 2;

    /**
     * Rows of a source with the corrections of the plausibility check
     * applied (a correction counts only while the cell in the file still has
     * the corrected original value), without empty and ignored rows;
     * $raw: all rows exactly as in the file; $all: all rows, corrected.
     */
    /** $withoutIgnored: fields whose finding was ignored are empty (what letters, accounts and mails use). */
    public function getTable(Source $source, ?int $limit = null, bool $raw = false, bool $all = false, bool $withoutIgnored = false): Table
    {
        if ($limit !== null) {
            $this->db->setLimit($limit, 0);
        }
        $set = $this->db->queryF(
            'SELECT row_no, data_json, skipped FROM xsa_tcd_row WHERE source_id = %s ORDER BY row_no',
            ['integer'],
            [$source->id]
        );
        $overrides = $raw ? [] : (new CheckRepository($this->db))->getOverrides($source->id);
        $ignored = !$raw && $withoutIgnored ? (new CheckRepository($this->db))->getIgnoredFields($source->id) : [];
        $columns = array_flip($source->header);
        $rows = [];
        $lines = [];
        while ($row = $this->db->fetchAssoc($set)) {
            if (!$raw && !$all && (int) ($row['skipped'] ?? 0) !== self::ROW_USED) {
                continue;
            }
            $line = (int) $row['row_no'];
            $cells = json_decode((string) $row['data_json'], true, 512, JSON_THROW_ON_ERROR);
            // ignored means not used: the field stays empty
            foreach ($ignored[$line] ?? [] as $column => $original) {
                $index = $columns[$column] ?? null;
                if ($index !== null && (string) ($cells[$index] ?? '') === $original) {
                    $cells[$index] = '';
                }
            }
            foreach ($overrides[$line] ?? [] as $column => $o) {
                $index = $columns[$column] ?? null;
                if ($index !== null && (string) ($cells[$index] ?? '') === $o['original']) {
                    $cells[$index] = $o['corrected'];
                }
            }
            $rows[] = $cells;
            $lines[] = $line;
        }
        return new Table($source->header, $rows, $lines);
    }

    /**
     * Marks the rows that are not used for letters (set by the check).
     *
     * @param list<int> $empty lines without values in the letter columns
     * @param list<int> $ignored lines ignored by the user
     */
    public function setSkipped(int $sourceId, array $empty, array $ignored): void
    {
        $this->db->manipulateF('UPDATE xsa_tcd_row SET skipped = %s WHERE source_id = %s', ['integer', 'integer'], [self::ROW_USED, $sourceId]);
        foreach ([self::ROW_EMPTY => $empty, self::ROW_IGNORED => $ignored] as $state => $lines) {
            if ($lines !== []) {
                $this->db->manipulateF(
                    'UPDATE xsa_tcd_row SET skipped = %s WHERE source_id = %s AND ' . $this->db->in('row_no', array_values(array_unique($lines)), false, 'integer'),
                    ['integer', 'integer'],
                    [$state, $sourceId]
                );
            }
        }
    }

    /** @return array{empty: int, ignored: int} number of skipped rows */
    public function countSkipped(int $sourceId): array
    {
        $set = $this->db->queryF(
            'SELECT skipped, COUNT(*) cnt FROM xsa_tcd_row WHERE source_id = %s AND skipped > 0 GROUP BY skipped',
            ['integer'],
            [$sourceId]
        );
        $counts = ['empty' => 0, 'ignored' => 0];
        while ($row = $this->db->fetchAssoc($set)) {
            $counts[(int) $row['skipped'] === self::ROW_EMPTY ? 'empty' : 'ignored'] = (int) $row['cnt'];
        }
        return $counts;
    }

    /**
     * Columns of the data set: those of the oldest file, null without files.
     *
     * @return list<string>|null
     */
    public function getReferenceHeader(int $entryId): ?array
    {
        $sources = $this->getByEntry($entryId);
        return $sources === [] ? null : $sources[0]->header;
    }

    public function isMerged(Source $source, array $referenceHeader): bool
    {
        return HeaderCheck::matches($referenceHeader, $source->header);
    }

    /** Field mapping of the entry on the reference columns (created if missing). */
    public function getMapping(int $entryId): FieldMapping
    {
        $header = $this->getReferenceHeader($entryId) ?? [];
        $map = $this->ensureMapping($entryId);
        return EntryMappingRepository::forHeader($map ?? [], $header);
    }

    /**
     * Makes sure the entry has a mapping for its columns: reuses a mapping
     * of an entry with the same columns, else suggests one by column name.
     *
     * @return array<string, \SchoolAdministration\Import\StandardField|null>|null
     */
    public function ensureMapping(int $entryId): ?array
    {
        $header = $this->getReferenceHeader($entryId);
        if ($header === null) {
            return null;
        }
        $mappings = new EntryMappingRepository($this->db);
        $map = $mappings->get($entryId);
        if ($map !== null && HeaderCheck::matches(array_keys($map), array_map([HeaderCheck::class, 'key'], $header))) {
            return $map;
        }
        $mapping = $mappings->findByHeader($header, $entryId)
            ?? new FieldMapping((new ColumnMatcher())->suggest($header));
        $mappings->save($entryId, $header, $mapping);
        return $mappings->get($entryId);
    }

    /** Field mapping of the entry: placeholders => columns, grouping column. */
    public function getPlaceholderMapping(int $entryId): PlaceholderMapping
    {
        $saved = (new PlaceholderMapRepository($this->db))->get($entryId);
        return new PlaceholderMapping($this->getReferenceHeader($entryId) ?? [], $saved['map'], $saved['group']);
    }

    /** Column that decides who gets one letter ("one letter per"), null without data. */
    public function getGroupColumn(int $entryId): ?string
    {
        return $this->getPlaceholderMapping($entryId)->groupColumn();
    }

    /** @return list<Trainee> all trainees of the merged files of the entry */
    public function getTrainees(int $entryId, ?int $limit = null): array
    {
        $header = $this->getReferenceHeader($entryId);
        $map = $this->ensureMapping($entryId);
        if ($header === null || $map === null) {
            return [];
        }
        $trainees = [];
        foreach ($this->getByEntry($entryId) as $source) {
            if (!$this->isMerged($source, $header)) {
                continue;
            }
            $table = $this->getTable($source, $limit, false, false, true);
            foreach (EntryMappingRepository::forHeader($map, $source->header)->apply($table, $source->title) as $trainee) {
                $trainees[] = $trainee;
                if ($limit !== null && count($trainees) >= $limit) {
                    return $trainees;
                }
            }
        }
        return $trainees;
    }

    private function insertRows(int $sourceId, Table $table): void
    {
        foreach ($table->rows as $index => $row) {
            $this->db->insert('xsa_tcd_row', [
                'id' => ['integer', $this->db->nextId('xsa_tcd_row')],
                'source_id' => ['integer', $sourceId],
                'row_no' => ['integer', $table->lineOf($index)],
                'data_json' => ['clob', json_encode($row, JSON_THROW_ON_ERROR)],
            ]);
        }
    }

    /** @param array<string, mixed> $row */
    private function toSource(array $row): Source
    {
        $options = json_decode((string) ($row['read_options'] ?? ''), true);
        return new Source(
            (int) $row['id'],
            (int) $row['entry_id'],
            (string) $row['title'],
            json_decode((string) $row['header_json'], true, 512, JSON_THROW_ON_ERROR),
            (int) $row['created'],
            (int) $row['row_count'],
            (string) ($row['origin'] ?? Source::UPLOAD),
            (int) ($row['file_ref_id'] ?? 0),
            is_array($options) ? $options : [],
            (int) ($row['last_read'] ?? 0)
        );
    }
}
