<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Groups of people the plugin distinguishes. Each entity is mapped to one
 * or more ILIAS global roles in the plugin configuration. Trainers have no
 * entity of their own: every company has one account for its trainers.
 */
enum Entity: string
{
    case TEACHERS = 'teachers';
    case STUDENTS = 'students';
    case MANAGEMENT = 'management';
    // the two groups of externals stand together on the page "Rollen"
    case PARENTS = 'parents';
    case COMPANIES = 'companies';

    /**
     * Entities with areas of their own (Administration > Areas). Teachers
     * and students use normal ILIAS.
     *
     * @return list<self>
     */
    public static function withAreas(): array
    {
        return [self::COMPANIES, self::PARENTS];
    }

    public function langKey(): string
    {
        return 'cfg_entity_' . $this->value;
    }
}
