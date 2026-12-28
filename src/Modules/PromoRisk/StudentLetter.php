<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\PromoRisk;

use SchoolAdministration\Hub\EntryRepository;
use SchoolAdministration\Module\ModuleRegistry;
use SchoolAdministration\Modules\PromoRisk\Data\LevelRepository;
use SchoolAdministration\Modules\PromoRisk\Data\PrRepository;
use SchoolAdministration\Modules\PromoRisk\Data\RiskCalc;
use SchoolAdministration\School\FullTime;

/**
 * The blue letter of one student for "Brief schreiben" (user decision
 * 2026-12-27): from the newest conference of the class. The risk levels
 * are entered only in the module itself.
 */
final class StudentLetter
{
    /**
     * null: no blue letter here (vocational school, module off, no access).
     *
     * @return array{entry: int, student: int, level: string, date: string}|null entry 0: no conference yet; student 0 or level '': no level yet
     */
    public static function find(\ilDBInterface $db, \ilPlugin $plugin, int $objId, int $refId, int $userId, string $key): ?array
    {
        $module = ModuleRegistry::get(PromoRiskModule::ID, $plugin);
        if (!$module instanceof PromoRiskModule || !ModuleRegistry::isEnabled(PromoRiskModule::ID) || !FullTime::isFullTime($db, $objId)) {
            return null;
        }
        $newest = null;
        foreach ((new EntryRepository($db))->getByObject($objId) as $entry) {
            if ($entry->module === PromoRiskModule::ID && ($newest === null || $entry->id > $newest->id)) {
                $newest = $entry;
            }
        }
        if ($newest === null) {
            return $module->mayCreate($objId, $refId, $userId) ? ['entry' => 0, 'student' => 0, 'level' => '', 'date' => ''] : null;
        }
        if (!$module->mayAccess($newest, $userId)) {
            return null;
        }
        $result = ['entry' => $newest->id, 'student' => 0, 'level' => '', 'date' => ''];
        $repo = new PrRepository($db);
        $pr = $repo->get($newest->id);
        $track = \ilObjSchoolAdministration::lookupSchoolFormId($objId);
        if ($pr === null || $track <= 0) {
            return $result;
        }
        $result['date'] = substr((string) $pr->conferenceDate, 0, 10);
        foreach ($repo->students($newest->id) as $s) {
            if ($s['key'] === $key) {
                $level = RiskCalc::studentLevel($repo->values($newest->id)[$s['id']] ?? [], $pr->subjects, (new LevelRepository($db, $plugin))->forTrack($track));
                $result['student'] = (int) $s['id'];
                $result['level'] = $level?->code ?? '';
            }
        }
        return $result;
    }
}
