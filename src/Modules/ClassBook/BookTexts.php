<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook;

use SchoolAdministration\Modules\ClassBook\Data\Marks;
use SchoolAdministration\Modules\ClassBook\Data\Patterns;
use SchoolAdministration\Modules\ClassBook\Data\Statistics;

/** The words of the class book that its pages and the backup share. Plain text. */
final class BookTexts
{
    public function __construct(private readonly \ilPlugin $plugin)
    {
    }

    private function txt(string $key): string
    {
        return $this->plugin->txt($key);
    }

    public static function date(string $day, string $format = 'd.m.Y'): string
    {
        return date($format, (int) strtotime($day));
    }

    public function dayName(string $day): string
    {
        return $this->txt('cb_day_' . date('N', (int) strtotime($day)));
    }

    /** Who made an entry, "Last, First"; 0: the deadline. */
    public function userName(int $userId): string
    {
        if ($userId === 0) {
            return $this->txt('cb_by_deadline');
        }
        $n = \ilObjUser::_lookupName($userId);
        $name = trim(($n['lastname'] ?? '') . ', ' . ($n['firstname'] ?? ''), ', ');
        return $name !== '' ? $name : $this->txt('cb_user_gone');
    }

    /** "Aufgabe bis 14.09.2026:" */
    public function taskLabel(array $lesson): string
    {
        return $lesson['due'] === '' ? $this->plugin->txt('cb_task') . ':' : sprintf($this->plugin->txt('cb_task_until'), self::date($lesson['due']));
    }

    /** "geht nach der 6. Stunde (12×)", long: with the number of occasions. @param array{kind: string, what: string, times: int, of: int, unexcused: int} $p */
    public function pattern(array $p, bool $long): string
    {
        $what = $p['kind'] === Patterns::WEEKDAY ? $this->txt('cb_day_' . $p['what']) : $p['what'];
        $text = sprintf($this->txt('cb_pattern_' . $p['kind']), $what);
        return $long ? $text . ': ' . sprintf($this->txt('cb_pattern_of_' . $p['kind']), $p['times'], $p['of']) . ($p['unexcused'] > 0 ? ', ' . sprintf($this->txt('cb_pattern_unexcused'), $p['unexcused']) : '')
            : $text . ' (' . $p['times'] . '×)';
    }

    /**
     * One line per kind with every date written out. The days with a
     * certificate are named once more as part of the excused ones.
     *
     * @param array<string, int> $counts from Statistics::count()
     * @param array<string, list<string>> $dates from Statistics::dates()
     * @param list<array<string, mixed>> $marks the marks behind them
     * @return list<array{0: string, 1: string, 2: string}> label, dates, kind
     */
    public function dateLines(array $counts, array $dates, array $marks): array
    {
        $lines = [];
        $dates['excused'] = [...$dates[Marks::EXCUSED], ...$dates[Marks::CERTIFICATE]];
        sort($dates['excused']);
        foreach ([Marks::PRESENT => 'present', 'partly' => 'partly', 'excused' => 'excused', Marks::CERTIFICATE => 'certificate', Marks::UNEXCUSED => 'unexcused', Marks::OPEN => 'open', Marks::LATE => 'late', 'VE' => 'late_excused', 'VU' => 'late_unexcused'] as $kind => $key) {
            if ($dates[$kind] === []) {
                continue;
            }
            $label = $this->txt('cb_sum_on_' . $key);
            if ($kind === Marks::LATE) {
                $label = sprintf($label, $counts['minutes']);
            }
            $minutes = $kind[0] === Marks::LATE ? Statistics::minutesOfDays($marks, $kind) : [];
            $lines[] = [$label, implode(', ', array_map(static fn(string $day): string => self::date($day, 'd.m.y') . ($minutes[$day] ?? ''), $dates[$kind])), (string) $kind];
        }
        return $lines;
    }
}
