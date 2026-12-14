<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Check\Finding;
use SchoolAdministration\Check\Severity;

/**
 * Plausibility check data of the data sources:
 * - findings with state (xsa_tcd_finding),
 * - corrections as overrides of single cells (xsa_tcd_override): they are
 *   applied when the data is used as long as the cell in the file still
 *   has the original value; the file itself is never changed silently.
 *   Automatic corrections (AutoFix: spaces, postal code zero, ...) are
 *   overrides by user AUTO (0) and are replaced at every check,
 * - "always ignore" per entry: rule + hash of the value (never the value
 *   itself), or a whole column / row (rule COLUMN / ROW with the header or
 *   "<source id>:<line>" as reference, xsa_tcd_check_ignore),
 * - time of the last check per source (xsa_tcd_source.checked_at).
 * Everything is deleted with its data source.
 */
final class CheckRepository
{
    /** changed_by of automatic corrections. */
    public const AUTO = 0;

    /** Rule of an ignored column in xsa_tcd_check_ignore. */
    private const COLUMN = '@column';
    /** Rule of an ignored row ("<source id>:<line>"). */
    private const ROW = '@row';

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    // findings -------------------------------------------------------------

    /** @return list<StoredFinding> in the order of the file */
    public function getFindings(int $sourceId): array
    {
        $set = $this->db->queryF('SELECT * FROM xsa_tcd_finding WHERE source_id = %s ORDER BY id', ['integer'], [$sourceId]);
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = $this->toFinding($row);
        }
        return $list;
    }

    public function getFinding(int $id): ?StoredFinding
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT * FROM xsa_tcd_finding WHERE id = %s', ['integer'], [$id]));
        return $row ? $this->toFinding($row) : null;
    }

    /**
     * Saves the result of a check: known findings (same cell, rule and
     * value) keep their state; a finding is corrected if an override for
     * its cell and value exists, ignored if rule + value are on the ignore
     * list of the entry; findings that no longer occur are removed.
     *
     * @param list<Finding> $findings of this source, in the order of the file
     */
    public function saveCheck(int $entryId, int $sourceId, array $findings): void
    {
        $known = [];
        foreach ($this->getFindings($sourceId) as $f) {
            $known[Finding::keyOf($f->sourceId, $f->line, $f->column, $f->rule, $f->original)] = $f;
        }
        $overrides = $this->getOverrides($sourceId);
        $ignored = $this->getIgnored($entryId);
        $ignoredColumns = array_flip(array_map([HeaderCheck::class, 'key'], $this->getIgnoredColumns($entryId)));
        $ignoredRows = array_flip($this->getIgnoredRows($entryId)[$sourceId] ?? []);
        $this->db->manipulateF('DELETE FROM xsa_tcd_finding WHERE source_id = %s', ['integer'], [$sourceId]);
        foreach ($findings as $finding) {
            $old = $known[$finding->key()] ?? null;
            $override = $overrides[$finding->line][$finding->column] ?? null;
            $state = $old?->state ?? StoredFinding::OPEN;
            $corrected = $old?->corrected;
            // only a correction by a person solves a finding
            if ($override !== null && !$override['auto'] && $override['original'] === $finding->original) {
                $state = StoredFinding::FIXED;
                $corrected = $override['corrected'];
            } elseif ($state === StoredFinding::FIXED) {
                // the correction was removed: the finding is open again
                $state = StoredFinding::OPEN;
                $corrected = null;
            }
            if ($state === StoredFinding::OPEN && (isset($ignored[self::ignoreKey($finding->rule, $finding->original)])
                || isset($ignoredColumns[HeaderCheck::key($finding->column)]) || isset($ignoredRows[$finding->line]))) {
                $state = StoredFinding::IGNORED;
            }
            $this->db->insert('xsa_tcd_finding', [
                'id' => ['integer', $this->db->nextId('xsa_tcd_finding')],
                'source_id' => ['integer', $sourceId],
                'row_no' => ['integer', $finding->line],
                'column_name' => ['text', mb_substr($finding->column, 0, 255)],
                'rule' => ['text', $finding->rule],
                'severity' => ['text', $finding->severity->value],
                'original' => ['text', mb_substr($finding->original, 0, 4000)],
                'suggestion' => ['text', $finding->suggestion !== null ? mb_substr($finding->suggestion, 0, 4000) : null],
                'state' => ['text', $state],
                'corrected' => ['text', $corrected],
                'changed_by' => ['integer', $old?->changedBy ?? 0],
                'changed_at' => ['integer', $old?->changedAt ?? 0],
            ]);
        }
        $this->db->update('xsa_tcd_source', ['checked_at' => ['integer', time()]], ['id' => ['integer', $sourceId]]);
    }

    public function setState(int $findingId, string $state, ?string $corrected, int $userId): void
    {
        $this->db->update('xsa_tcd_finding', [
            'state' => ['text', $state],
            'corrected' => ['text', $corrected],
            'changed_by' => ['integer', $userId],
            'changed_at' => ['integer', time()],
        ], ['id' => ['integer', $findingId]]);
    }

    /** @return array{checked_at: int, errors: int, warnings: int} open findings; checked_at 0 = not checked */
    public function getStatus(int $sourceId): array
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT checked_at FROM xsa_tcd_source WHERE id = %s', ['integer'], [$sourceId]));
        $status = ['checked_at' => (int) ($row['checked_at'] ?? 0), 'errors' => 0, 'warnings' => 0];
        $set = $this->db->queryF(
            'SELECT severity, COUNT(*) cnt FROM xsa_tcd_finding WHERE source_id = %s AND state = %s GROUP BY severity',
            ['integer', 'text'],
            [$sourceId, StoredFinding::OPEN]
        );
        while ($r = $this->db->fetchAssoc($set)) {
            $status[$r['severity'] === Severity::ERROR->value ? 'errors' : 'warnings'] = (int) $r['cnt'];
        }
        return $status;
    }

    /** Number of open errors in all data sources of an entry (warning before printing). */
    public function countOpenErrors(int $entryId): int
    {
        $row = $this->db->fetchAssoc($this->db->queryF(
            'SELECT COUNT(*) cnt FROM xsa_tcd_finding f JOIN xsa_tcd_source s ON s.id = f.source_id '
            . 'WHERE s.entry_id = %s AND f.state = %s AND f.severity = %s',
            ['integer', 'text', 'text'],
            [$entryId, StoredFinding::OPEN, Severity::ERROR->value]
        ));
        return (int) ($row['cnt'] ?? 0);
    }

    // overrides ------------------------------------------------------------

    /** @return array<int, array<string, array{original: string, corrected: string, auto: bool}>> line => column => override */
    /**
     * Fields whose finding was ignored: their value is not used (letters,
     * accounts, mails). Only while the cell still has the checked value.
     *
     * @return array<int, array<string, string>> line => column => original value
     */
    public function getIgnoredFields(int $sourceId): array
    {
        $set = $this->db->queryF(
            'SELECT row_no, column_name, original FROM xsa_tcd_finding WHERE source_id = %s AND state = %s',
            ['integer', 'text'],
            [$sourceId, StoredFinding::IGNORED]
        );
        $fields = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $fields[(int) $row['row_no']][(string) $row['column_name']] = (string) ($row['original'] ?? '');
        }
        return $fields;
    }

    public function getOverrides(int $sourceId): array
    {
        $set = $this->db->queryF(
            'SELECT row_no, column_name, original, corrected, changed_by FROM xsa_tcd_override WHERE source_id = %s',
            ['integer'],
            [$sourceId]
        );
        $map = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $map[(int) $row['row_no']][(string) $row['column_name']] = [
                'original' => (string) ($row['original'] ?? ''),
                'corrected' => (string) ($row['corrected'] ?? ''),
                'auto' => (int) $row['changed_by'] === self::AUTO,
            ];
        }
        return $map;
    }

    /** Sets the corrected value of a cell; equal to the original removes the correction. */
    public function setOverride(int $sourceId, int $line, string $column, string $original, string $corrected, int $userId): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_override WHERE source_id = %s AND row_no = %s AND column_name = %s',
            ['integer', 'integer', 'text'],
            [$sourceId, $line, $column]
        );
        if ($corrected === $original) {
            return;
        }
        $this->db->insert('xsa_tcd_override', [
            'id' => ['integer', $this->db->nextId('xsa_tcd_override')],
            'source_id' => ['integer', $sourceId],
            'row_no' => ['integer', $line],
            'column_name' => ['text', mb_substr($column, 0, 255)],
            'original' => ['text', mb_substr($original, 0, 4000)],
            'corrected' => ['text', mb_substr($corrected, 0, 4000)],
            'changed_by' => ['integer', $userId],
            'changed_at' => ['integer', time()],
        ]);
    }

    /** Discards the correction of one cell (undo). */
    public function removeOverride(int $sourceId, int $line, string $column): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_override WHERE source_id = %s AND row_no = %s AND column_name = %s',
            ['integer', 'integer', 'text'],
            [$sourceId, $line, $column]
        );
    }

    /**
     * Removes corrections whose cell no longer has the original value in the
     * file (the file was changed or corrected).
     *
     * @param array<int, array<string, string>> $raw line => column => value as in the file
     */
    public function dropStaleOverrides(int $sourceId, array $raw): void
    {
        foreach ($this->getOverrides($sourceId) as $line => $columns) {
            foreach ($columns as $column => $o) {
                if (($raw[$line][$column] ?? null) !== $o['original']) {
                    $this->db->manipulateF(
                        'DELETE FROM xsa_tcd_override WHERE source_id = %s AND row_no = %s AND column_name = %s',
                        ['integer', 'integer', 'text'],
                        [$sourceId, $line, $column]
                    );
                }
            }
        }
    }

    /**
     * Replaces the automatic corrections of a source; cells corrected by a
     * person keep their correction.
     *
     * @param list<array{line: int, column: string, before: string, after: string}> $fixes
     */
    public function replaceAutoFixes(int $sourceId, array $fixes): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_override WHERE source_id = %s AND changed_by = %s',
            ['integer', 'integer'],
            [$sourceId, self::AUTO]
        );
        $manual = $this->getOverrides($sourceId);
        foreach ($fixes as $fix) {
            if (!isset($manual[$fix['line']][$fix['column']])) {
                $this->setOverride($sourceId, $fix['line'], $fix['column'], $fix['before'], $fix['after'], self::AUTO);
            }
        }
    }

    /** @return list<array{line: int, column: string, before: string, after: string}> automatic corrections in file order */
    public function getAutoFixes(int $sourceId): array
    {
        $set = $this->db->queryF(
            'SELECT row_no, column_name, original, corrected FROM xsa_tcd_override WHERE source_id = %s AND changed_by = %s ORDER BY row_no, id',
            ['integer', 'integer'],
            [$sourceId, self::AUTO]
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $list[] = ['line' => (int) $row['row_no'], 'column' => (string) $row['column_name'], 'before' => (string) ($row['original'] ?? ''), 'after' => (string) ($row['corrected'] ?? '')];
        }
        return $list;
    }

    public function deleteOverrides(int $sourceId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_override WHERE source_id = %s', ['integer'], [$sourceId]);
    }

    public function countOverrides(int $sourceId): int
    {
        $row = $this->db->fetchAssoc($this->db->queryF('SELECT COUNT(*) cnt FROM xsa_tcd_override WHERE source_id = %s', ['integer'], [$sourceId]));
        return (int) ($row['cnt'] ?? 0);
    }

    // ignore list ----------------------------------------------------------

    /**
     * "Always ignore this value": only the hash of the cell value is stored,
     * never the value itself (personal data stays only in the data source).
     */
    public function ignoreAlways(int $entryId, string $rule, string $value): void
    {
        $this->db->replace('xsa_tcd_check_ignore', self::ignoreKeyFields($entryId, $rule, $value), self::ignoreRef($rule, $value));
    }

    /** @return array<string, array{0: string, 1: int|string}> primary key of an ignore row */
    public static function ignoreKeyFields(int $entryId, string $rule, string $value): array
    {
        return ['entry_id' => ['integer', $entryId], 'rule' => ['text', $rule], 'value_hash' => ['text', sha1($value)]];
    }

    /**
     * Plain reference stored next to the hash: only for an ignored column
     * (its header) or row ("<source id>:<line>"), never for a cell value.
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function ignoreRef(string $rule, string $value): array
    {
        return ['ignored_ref' => ['text', in_array($rule, [self::COLUMN, self::ROW], true) ? mb_substr($value, 0, 1000) : null]];
    }

    /** @return array<string, true> */
    public function getIgnored(int $entryId): array
    {
        $set = $this->db->queryF('SELECT rule, value_hash FROM xsa_tcd_check_ignore WHERE entry_id = %s', ['integer'], [$entryId]);
        $keys = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $keys[$row['rule'] . '|' . $row['value_hash']] = true;
        }
        return $keys;
    }

    /** Column no longer checked in this entry ("ignore this field"). */
    public function ignoreColumn(int $entryId, string $column): void
    {
        // hash of the normalized key, the header as shown for the list
        $this->db->replace(
            'xsa_tcd_check_ignore',
            self::ignoreKeyFields($entryId, self::COLUMN, HeaderCheck::key($column)),
            self::ignoreRef(self::COLUMN, $column)
        );
    }

    public function unignoreColumn(int $entryId, string $column): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_check_ignore WHERE entry_id = %s AND rule = %s AND value_hash = %s',
            ['integer', 'text', 'text'],
            [$entryId, self::COLUMN, sha1(HeaderCheck::key($column))]
        );
    }

    /** @return list<string> ignored columns of the entry (names as shown) */
    public function getIgnoredColumns(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT ignored_ref FROM xsa_tcd_check_ignore WHERE entry_id = %s AND rule = %s',
            ['integer', 'text'],
            [$entryId, self::COLUMN]
        );
        $columns = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $columns[] = (string) $row['ignored_ref'];
        }
        return $columns;
    }

    /** "Ignore whole row": the row is not used for letters, its findings are ignored. */
    public function ignoreRow(int $entryId, int $sourceId, int $line): void
    {
        $this->ignoreAlways($entryId, self::ROW, $sourceId . ':' . $line);
    }

    public function unignoreRow(int $entryId, int $sourceId, int $line): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_check_ignore WHERE entry_id = %s AND rule = %s AND value_hash = %s',
            ['integer', 'text', 'text'],
            [$entryId, self::ROW, sha1($sourceId . ':' . $line)]
        );
    }

    /** Lifts "always ignore this value" (undo of an ignored entry). */
    public function unignoreAlways(int $entryId, string $rule, string $value): void
    {
        $this->db->manipulateF(
            'DELETE FROM xsa_tcd_check_ignore WHERE entry_id = %s AND rule = %s AND value_hash = %s',
            ['integer', 'text', 'text'],
            [$entryId, $rule, sha1($value)]
        );
    }

    /** @return array<int, list<int>> source id => ignored lines */
    public function getIgnoredRows(int $entryId): array
    {
        $set = $this->db->queryF(
            'SELECT ignored_ref FROM xsa_tcd_check_ignore WHERE entry_id = %s AND rule = %s',
            ['integer', 'text'],
            [$entryId, self::ROW]
        );
        $rows = [];
        while ($row = $this->db->fetchAssoc($set)) {
            [$source, $line] = array_map('intval', explode(':', (string) $row['ignored_ref']) + [0, 0]);
            $rows[$source][] = $line;
        }
        return $rows;
    }

    public static function ignoreKey(string $rule, string $value): string
    {
        return $rule . '|' . sha1($value);
    }

    public function deleteEntry(int $entryId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_check_ignore WHERE entry_id = %s', ['integer'], [$entryId]);
    }

    /** Deletes findings and corrections of a data source (with the source). */
    public function deleteSource(int $sourceId): void
    {
        $this->db->manipulateF('DELETE FROM xsa_tcd_finding WHERE source_id = %s', ['integer'], [$sourceId]);
        $this->deleteOverrides($sourceId);
    }

    /** @param array<string, mixed> $row */
    private function toFinding(array $row): StoredFinding
    {
        return new StoredFinding(
            (int) $row['id'],
            (int) $row['source_id'],
            (int) $row['row_no'],
            (string) $row['column_name'],
            (string) $row['rule'],
            Severity::tryFrom((string) $row['severity']) ?? Severity::WARNING,
            (string) ($row['original'] ?? ''),
            $row['suggestion'] !== null ? (string) $row['suggestion'] : null,
            (string) $row['state'],
            $row['corrected'] !== null ? (string) $row['corrected'] : null,
            (int) $row['changed_by'],
            (int) $row['changed_at']
        );
    }
}
