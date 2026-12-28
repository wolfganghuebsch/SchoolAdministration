<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * Days made before 1.7.89 kept the corrections of the old plausibility
 * check beside the rows (xsa_tcd_override, ignored findings in
 * xsa_tcd_finding). DB step 86 drops these tables; before that the values
 * are written into the rows, so letters and accounts of such days stay
 * the same (user decision 2026-12-24).
 */
final class OldCorrections
{
    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /**
     * One row as letters used it: ignored fields are empty, corrections
     * count only while the cell still has the corrected original value.
     *
     * @param list<string> $header
     * @param list<mixed> $cells
     * @param array<string, string> $ignored column => original value
     * @param array<string, array{original: string, corrected: string}> $overrides by column
     * @return list<mixed>
     */
    public static function apply(array $header, array $cells, array $ignored, array $overrides): array
    {
        $columns = array_flip($header);
        foreach ($ignored as $column => $original) {
            $index = $columns[$column] ?? null;
            if ($index !== null && (string) ($cells[$index] ?? '') === $original) {
                $cells[$index] = '';
            }
        }
        foreach ($overrides as $column => $o) {
            $index = $columns[$column] ?? null;
            if ($index !== null && (string) ($cells[$index] ?? '') === $o['original']) {
                $cells[$index] = $o['corrected'];
            }
        }
        return $cells;
    }

    /** Both old tables must exist. Running it again changes nothing. @return int number of changed rows */
    public function writeIntoRows(): int
    {
        $ignored = [];
        $set = $this->db->queryF(
            'SELECT source_id, row_no, column_name, original FROM xsa_tcd_finding WHERE state = %s',
            ['text'],
            ['ignored']
        );
        while ($o = $this->db->fetchAssoc($set)) {
            $ignored[(int) $o['source_id']][(int) $o['row_no']][(string) $o['column_name']] = (string) ($o['original'] ?? '');
        }
        $overrides = [];
        $set = $this->db->query('SELECT source_id, row_no, column_name, original, corrected FROM xsa_tcd_override');
        while ($o = $this->db->fetchAssoc($set)) {
            $overrides[(int) $o['source_id']][(int) $o['row_no']][(string) $o['column_name']] = [
                'original' => (string) ($o['original'] ?? ''),
                'corrected' => (string) ($o['corrected'] ?? ''),
            ];
        }
        $count = 0;
        foreach (array_keys($ignored + $overrides) as $sourceId) {
            $set = $this->db->queryF('SELECT header_json FROM xsa_tcd_source WHERE id = %s', ['integer'], [$sourceId]);
            $source = $this->db->fetchAssoc($set);
            if (!$source) {
                continue;
            }
            $header = json_decode((string) $source['header_json'], true, 512, JSON_THROW_ON_ERROR);
            $rows = [];
            $set = $this->db->queryF('SELECT id, row_no, data_json FROM xsa_tcd_row WHERE source_id = %s', ['integer'], [$sourceId]);
            while ($row = $this->db->fetchAssoc($set)) {
                $rows[] = $row;
            }
            foreach ($rows as $row) {
                $line = (int) $row['row_no'];
                $cells = json_decode((string) $row['data_json'], true, 512, JSON_THROW_ON_ERROR);
                $new = self::apply($header, $cells, $ignored[$sourceId][$line] ?? [], $overrides[$sourceId][$line] ?? []);
                if ($new !== $cells) {
                    $this->db->update(
                        'xsa_tcd_row',
                        ['data_json' => ['clob', json_encode($new, JSON_THROW_ON_ERROR)]],
                        ['id' => ['integer', (int) $row['id']]]
                    );
                    $count++;
                }
            }
        }
        return $count;
    }
}
