<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Modules\TrainerConsultationDay\Settings\Audience;
use SchoolAdministration\Modules\TrainerConsultationDay\Settings\DaySettings;
use SchoolAdministration\School\GapCheck;

/**
 * Which fields of the student data a consultation day needs (user decision
 * 2026-12-25: only gaps that matter for the process). By letter: the
 * address of the company and what the template prints; by e-mail: the
 * e-mail address. The trainer only if there is one invitation per trainer.
 * A day for parents needs the same of the first parent, never of a company.
 */
final class DayGaps
{
    /**
     * @param list<string> $columns columns of the day the letter template uses
     * @return list<string> items of GapCheck
     */
    public static function items(string $inviteBy, bool $perTrainer, array $columns = [], string $audience = Audience::COMPANIES): array
    {
        $parents = Audience::isParents($audience);
        $items = ['last_name', 'first_name', $parents ? GapCheck::NO_PARENTS : 'c_name', ...self::required($inviteBy, $audience)];
        if ($perTrainer && !$parents) {
            $items[] = 'c_contact';
        }
        if ($inviteBy !== DaySettings::BY_MAIL) {
            foreach ($columns as $column) {
                $items[] = (string) SchoolSource::fieldOf($column, $audience);
            }
        }
        return array_values(array_intersect(GapCheck::allItems(), $items));
    }

    /**
     * Without these there is no invitation: missing even if nobody has them.
     *
     * @return list<string>
     */
    public static function required(string $inviteBy, string $audience = Audience::COMPANIES): array
    {
        $prefix = Audience::isParents($audience) ? 'p1_' : 'c_';
        return array_map(
            static fn(string $field): string => $prefix . $field,
            $inviteBy === DaySettings::BY_MAIL ? ['email'] : ['street', 'postal_code', 'city']
        );
    }
}
