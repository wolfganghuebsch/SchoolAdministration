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

    /** Replaces the rows of a source with a newly read table (student data changed). */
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
     * Rows of a source, without rows marked as not used (older days);
     * $raw / $all: all rows.
     */
    public function getTable(Source $source, ?int $limit = null, bool $raw = false, bool $all = false): Table
    {
        if ($limit !== null) {
            $this->db->setLimit($limit, 0);
        }
        $set = $this->db->queryF(
            'SELECT row_no, data_json, skipped FROM xsa_tcd_row WHERE source_id = %s ORDER BY row_no',
            ['integer'],
            [$source->id]
        );
        $rows = [];
        $lines = [];
        while ($row = $this->db->fetchAssoc($set)) {
            if (!$raw && !$all && (int) ($row['skipped'] ?? 0) !== self::ROW_USED) {
                continue;
            }
            $line = (int) $row['row_no'];
            $cells = json_decode((string) $row['data_json'], true, 512, JSON_THROW_ON_ERROR);
            $rows[] = $cells;
            $lines[] = $line;
        }
        return new Table($source->header, $rows, $lines);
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
            $table = $this->getTable($source, $limit);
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
