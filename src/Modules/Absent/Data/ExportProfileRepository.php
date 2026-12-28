<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

use SchoolAdministration\Modules\Absent\AbsentModule;

/**
 * Export templates of the module, kept in the shared mapping pattern list
 * (xsa_map_pattern, module "absent", school-wide). map_json holds the
 * header of the sample file and field => column.
 */
final class ExportProfileRepository
{
    private const TABLE = 'xsa_map_pattern';
    /** Name of the export template made at first use (the program's own name). */
    public const BBS_TITLE = 'BBS-Verwaltung (Schülerdaten)';
    /** Setting: the example format was created once. */
    private const SEEDED = 'abs_profile_seeded';

    public const BBS_HEADER = [
        'Nr', 'Name', 'Vorname', 'Anrede', 'Mail', 'Strasse', 'PLZ', 'Ort', 'Geburtstag', 'Geburtsort', 'Tel', 'Mobil', 'Fax',
        'ErzBer1Name', 'ErzBer1Vorname', 'ErzBer1Strasse', 'ErzBer1PLZ', 'ErzBer1Ort', 'ErzBer1Tel', 'ErzBer1Mobil',
        'ErzBer2Name', 'ErzBer2Vorname', 'ErzBer2Strasse', 'ErzBer2PLZ', 'ErzBer2Ort', 'ErzBer2Tel', 'ErzBer2Mobil',
    ];

    public function __construct(private readonly \ilDBInterface $db)
    {
    }

    /** @return list<ExportProfile> sorted by title; creates the BBS-Verwaltung template if there is none */
    public function all(): array
    {
        $profiles = $this->query('', [], []);
        $settings = new \SchoolAdministration\Config\Settings();
        // the BBS-Verwaltung example only once: a deleted one never comes back
        if ($profiles === [] && $settings->get(self::SEEDED) !== '1') {
            $settings->set(self::SEEDED, '1');
            $this->save(ExportProfile::suggested(self::BBS_TITLE, self::BBS_HEADER), 0);
            $profiles = $this->query('', [], []);
        }
        return $profiles;
    }

    public function get(int $id): ?ExportProfile
    {
        return $id > 0 ? ($this->query('AND id = %s', ['integer'], [$id])[0] ?? null) : null;
    }

    /** @return list<string> */
    public function titles(): array
    {
        return array_map(static fn(ExportProfile $p): string => $p->title, $this->query('', [], []));
    }

    /** Creates (id 0) or updates; returns the id. */
    public function save(ExportProfile $profile, int $ownerId): int
    {
        $json = (string) json_encode(['header' => $profile->header, 'map' => $profile->map, 'examples' => $profile->examples], JSON_UNESCAPED_UNICODE);
        $values = [
            'title' => ['text', mb_substr($profile->title, 0, 255)],
            'hash' => ['text', sha1($json)],
            'map_json' => ['clob', $json],
        ];
        if ($profile->id > 0) {
            $this->db->update(self::TABLE, $values, ['id' => ['integer', $profile->id], 'module' => ['text', AbsentModule::ID]]);
            return $profile->id;
        }
        $id = $this->db->nextId(self::TABLE);
        $this->db->insert(self::TABLE, $values + [
            'id' => ['integer', $id],
            'owner' => ['integer', $ownerId],
            'school' => ['integer', 1],
            'is_default' => ['integer', 0],
            'created' => ['integer', time()],
            'module' => ['text', AbsentModule::ID],
        ]);
        return $id;
    }

    public function delete(int $id): void
    {
        (new \SchoolAdministration\Config\Settings())->set(self::SEEDED, '1');
        $this->db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s AND module = %s', ['integer', 'text'], [$id, AbsentModule::ID]);
        $this->db->manipulateF('UPDATE xsa_abs_school_form SET profile_id = 0 WHERE profile_id = %s', ['integer'], [$id]);
    }

    /** @return list<ExportProfile> */
    private function query(string $where, array $types, array $values): array
    {
        $set = $this->db->queryF(
            'SELECT id, title, map_json FROM ' . self::TABLE . ' WHERE module = %s ' . $where . ' ORDER BY title, id',
            array_merge(['text'], $types),
            array_merge([AbsentModule::ID], $values)
        );
        $list = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $data = json_decode((string) ($row['map_json'] ?? ''), true);
            $header = is_array($data['header'] ?? null) ? array_values(array_map('strval', $data['header'])) : [];
            $map = [];
            foreach (ImportProfile::fields() as $field) {
                $column = $data['map'][$field] ?? null;
                $map[$field] = is_string($column) && $column !== '' ? $column : null;
            }
            $list[] = new ExportProfile((int) $row['id'], (string) $row['title'], $header, $map, ExportProfile::cleanExamples($data['examples'] ?? [], $header));
        }
        return $list;
    }
}
