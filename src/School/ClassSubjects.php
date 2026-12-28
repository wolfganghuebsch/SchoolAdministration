<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Hub\TrashPurge;
use SchoolAdministration\Modules\Grades\Data\QueryRepository;
use SchoolAdministration\Modules\Grades\GradesModule;
use SchoolAdministration\Modules\PromoRisk\Data\OwnTemplateRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrEntry;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\PromoRiskModule;

/**
 * The subjects of a class (user decision 2026-12-27: "jede klasse hat eigene
 * fächer"), entered once in the tab "Fächer" of the object
 * (xsa_data.subjects_json). New entries of the modules start with them;
 * entries that have subjects keep their own.
 */
final class ClassSubjects
{
    public function __construct(private readonly \ilDBInterface $db, private readonly int $objId)
    {
    }

    /** @return list<string> */
    public function all(): array
    {
        $set = $this->db->queryF('SELECT subjects_json FROM xsa_data WHERE id = %s', ['integer'], [$this->objId]);
        return self::decode((string) ($this->db->fetchAssoc($set)['subjects_json'] ?? ''));
    }

    /** @param list<string> $subjects */
    public function save(array $subjects): void
    {
        $subjects = self::clean($subjects);
        $this->db->update(
            'xsa_data',
            ['subjects_json' => ['clob', $subjects === [] ? null : (string) json_encode($subjects, JSON_UNESCAPED_UNICODE)]],
            ['id' => ['integer', $this->objId]]
        );
    }

    /** @return list<string> */
    public static function decode(string $json): array
    {
        $list = json_decode($json, true);
        return is_array($list) ? self::clean(array_filter($list, 'is_string')) : [];
    }

    /**
     * Trimmed, without empty and repeated ones, in the given order.
     *
     * @param array<string> $subjects
     * @return list<string>
     */
    public static function clean(array $subjects): array
    {
        return PrEntry::parseSubjects(implode("\n", $subjects));
    }

    /**
     * Where subjects are there already: the entries of this class, other
     * classes this person manages (e.g. the one of last year) and her own
     * templates of "Gefährdung der Versetzung".
     *
     * @return array<string, array{kind: string, title: string, subjects: list<string>}>
     */
    public function sources(int $userId): array
    {
        $sources = [];
        $entries = (new EntryRepository($this->db))->getByObject($this->objId);
        usort($entries, static fn($a, $b): int => $b->id <=> $a->id);
        foreach ($entries as $entry) {
            $subjects = match ($entry->module) {
                PromoRiskModule::ID => (new PrRepository($this->db))->get($entry->id)?->subjects ?? [],
                GradesModule::ID => $this->ofQuery($entry->id),
                default => [],
            };
            if ($subjects !== []) {
                $sources['e' . $entry->id] = ['kind' => 'entry', 'title' => $entry->title, 'subjects' => $subjects];
            }
        }
        $set = $this->db->queryF('SELECT id, subjects_json FROM xsa_data WHERE id <> %s AND subjects_json IS NOT NULL', ['integer'], [$this->objId]);
        $classes = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $objId = (int) $row['id'];
            $subjects = self::decode((string) $row['subjects_json']);
            if ($subjects !== [] && TrashPurge::isAlive($objId) && self::mayRead($objId, $userId)) {
                $classes['o' . $objId] = ['kind' => 'class', 'title' => \ilObjSchoolAdministration::lookupClassTitle($objId), 'subjects' => $subjects];
            }
        }
        uasort($classes, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
        $sources += $classes;
        foreach ((new OwnTemplateRepository($this->db))->forOwner($userId) as $t) {
            if ($t['subjects'] !== []) {
                $sources['t' . $t['id']] = ['kind' => 'template', 'title' => $t['title'], 'subjects' => $t['subjects']];
            }
        }
        return $sources;
    }

    /** @return list<string> subjects of a Notenabfrage of the kind "Fächer" */
    private function ofQuery(int $entryId): array
    {
        $query = (new QueryRepository($this->db))->get($entryId);
        return $query !== null && $query->isSubjects() ? self::clean(array_column($query->columns, 'title')) : [];
    }

    private static function mayRead(int $objId, int $userId): bool
    {
        foreach (\ilObject::_getAllReferences($objId) as $refId) {
            if (SchoolAccess::mayAdminister((int) $refId, $userId)) {
                return true;
            }
        }
        return false;
    }
}
