<?php

declare(strict_types=1);

namespace SchoolAdministration\Calendar;

/**
 * One appointment the plugin puts into the ILIAS calendar of one person
 * (user decision 2026-12-17): a date of a module ("Abgeben bis", "Noten
 * eintragen bis", a conference …). Never a student's name.
 */
final class CalendarItem
{
    public function __construct(
        public readonly int $usrId,
        /** source, e.g. "sbm:12" (unique per person) */
        public readonly string $key,
        public readonly string $title,
        /** Y-m-d */
        public readonly string $date,
        /** H:i, '' = all day */
        public readonly string $time = '',
        public readonly string $description = '',
        /** module entry it comes from (0: none), for links; not part of the appointment */
        public readonly int $entryId = 0
    ) {
    }

    public function hash(): string
    {
        return md5($this->title . '|' . $this->date . '|' . $this->time . '|' . $this->description);
    }

    /**
     * What to do: items to create, items to change (with their calendar
     * id), calendar ids to delete (done or gone).
     *
     * @param list<self> $wanted
     * @param array<string, array{cal_id: int, hash: string}> $existing "usr|key" => stored
     * @return array{create: list<self>, update: list<array{0: self, 1: int}>, delete: array<string, int>}
     */
    public static function diff(array $wanted, array $existing): array
    {
        $create = [];
        $update = [];
        $seen = [];
        foreach ($wanted as $item) {
            $id = $item->usrId . '|' . $item->key;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (!isset($existing[$id])) {
                $create[] = $item;
            } elseif ($existing[$id]['hash'] !== $item->hash()) {
                $update[] = [$item, $existing[$id]['cal_id']];
            }
        }
        $delete = [];
        foreach ($existing as $id => $row) {
            if (!isset($seen[$id])) {
                $delete[$id] = $row['cal_id'];
            }
        }
        return ['create' => $create, 'update' => $update, 'delete' => $delete];
    }
}
