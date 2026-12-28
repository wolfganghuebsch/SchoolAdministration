<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Settings;

use SchoolAdministration\Config\Entity;

/**
 * Who a consultation day invites (user decision 2026-12-27): the companies
 * (default, all days before that) or the parents, of the minors only or of
 * all students. Texts for parents are own language variables
 * "<key>_parents"; the plugin takes them for every page, letter and mail of
 * a parents' day (ilSchoolAdministrationPlugin::txt()), else "<key>".
 */
final class Audience
{
    public const COMPANIES = 'companies';
    /** Parents of the students who are minors on the day. */
    public const PARENTS = 'parents';
    /** Parents of all students, also of adults. */
    public const PARENTS_ALL = 'parents_all';

    /** Ending of the language variables for parents. */
    public const TEXT_SUFFIX = '_parents';

    private static string $current = self::COMPANIES;

    public static function normalize(string $value): string
    {
        return in_array($value, [self::PARENTS, self::PARENTS_ALL], true) ? $value : self::COMPANIES;
    }

    public static function isParents(string $audience): bool
    {
        return self::normalize($audience) !== self::COMPANIES;
    }

    /** The group of people whose role gets the accounts of the day (Administration › Roles). */
    public static function entity(string $audience): Entity
    {
        return self::isParents($audience) ? Entity::PARENTS : Entity::COMPANIES;
    }

    public static function ofEntry(\ilDBInterface $db, int $entryId): string
    {
        $set = $db->queryF('SELECT audience FROM xsa_tcd_day WHERE entry_id = %s', ['integer'], [$entryId]);
        $row = $db->fetchAssoc($set);
        return $row ? self::normalize((string) ($row['audience'] ?? '')) : self::defaultFor($db, $entryId);
    }

    /**
     * A new day (nothing saved yet) follows the Bildungsgang of its class
     * (user decision 2026-12-27): vocational school = companies, full-time
     * = parents; changeable in "1. Termin". Without a known class and in a
     * demo object: companies, as before.
     */
    public static function defaultFor(\ilDBInterface $db, int $entryId): string
    {
        $set = $db->queryF('SELECT obj_id FROM xsa_entry WHERE id = %s', ['integer'], [$entryId]);
        $objId = (int) ($db->fetchAssoc($set)['obj_id'] ?? 0);
        // a day that already has data keeps the group it was written for (days made before 1.7.172: companies)
        $set = $db->queryF('SELECT origin, header_json FROM xsa_tcd_source WHERE entry_id = %s ORDER BY id', ['integer'], [$entryId]);
        if ($row = $db->fetchAssoc($set)) {
            $header = json_decode((string) $row['header_json'], true);
            return (string) $row['origin'] === \SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource::ORIGIN
                && is_array($header) && $header === \SchoolAdministration\Modules\TrainerConsultationDay\Data\SchoolSource::header(self::PARENTS)
                ? self::PARENTS : self::COMPANIES;
        }
        if ($objId <= 0 || \SchoolAdministration\Demo\Demo::isDemo($objId)) {
            return self::COMPANIES;
        }
        return \SchoolAdministration\School\FullTime::isFullTime($db, $objId) ? self::PARENTS : self::COMPANIES;
    }

    /** The texts of the rest of the request are for this audience (pages of one day). */
    public static function enter(string $audience): void
    {
        self::$current = self::normalize($audience);
    }

    /**
     * Only the texts of $action are for this audience (mails, a day on a
     * page of something else).
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function within(string $audience, callable $action): mixed
    {
        $before = self::$current;
        self::enter($audience);
        try {
            return $action();
        } finally {
            self::$current = $before;
        }
    }

    /** Name of an administration setting that parents have their own of ("tcd_invite_body_parents"). */
    public static function setting(string $key): string
    {
        return $key . (self::textsForParents() ? self::TEXT_SUFFIX : '');
    }

    public static function textsForParents(): bool
    {
        return self::isParents(self::$current);
    }
}
