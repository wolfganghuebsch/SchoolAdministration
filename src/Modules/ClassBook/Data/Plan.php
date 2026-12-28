<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The days of a class book: its periods (any number, added later too) with
 * the weekdays switched on. A day with entries always counts, also if its
 * weekday is switched off later.
 */
final class Plan
{
    /** @var array<string, true> */
    private array $used;

    /**
     * @param list<array{from: string, to: string}> $periods "Y-m-d"
     * @param list<int> $weekdays 1 = Monday … 7 = Sunday
     * @param list<string> $usedDays days with entries
     */
    public function __construct(public readonly array $periods, public readonly array $weekdays, array $usedDays = [])
    {
        $this->used = array_fill_keys($usedDays, true);
    }

    /** A real date "Y-m-d". */
    public static function isDate(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function add(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /** Monday of the week. */
    public static function monday(string $day): string
    {
        return self::add($day, 1 - (int) (new \DateTimeImmutable($day))->format('N'));
    }

    public function inPeriod(string $day): bool
    {
        foreach ($this->periods as $p) {
            if ($day >= $p['from'] && $day <= $p['to']) {
                return true;
            }
        }
        return false;
    }

    public function isDay(string $day): bool
    {
        return $this->inPeriod($day)
            && (isset($this->used[$day]) || in_array((int) (new \DateTimeImmutable($day))->format('N'), $this->weekdays, true));
    }

    public function first(): ?string
    {
        return $this->periods === [] ? null : min(array_column($this->periods, 'from'));
    }

    public function last(): ?string
    {
        return $this->periods === [] ? null : max(array_column($this->periods, 'to'));
    }

    /** Next day of the class book after a day, null: none. */
    public function next(string $day): ?string
    {
        if ($this->periods === []) {
            return null;
        }
        for ($d = max(self::add($day, 1), $this->first()); $d <= $this->last(); $d = self::add($d, 1)) {
            if ($this->isDay($d)) {
                return $d;
            }
        }
        return null;
    }

    public function previous(string $day): ?string
    {
        if ($this->periods === []) {
            return null;
        }
        for ($d = min(self::add($day, -1), $this->last()); $d >= $this->first(); $d = self::add($d, -1)) {
            if ($this->isDay($d)) {
                return $d;
            }
        }
        return null;
    }

    /** The day itself, else the last one before it, else the first one after it. */
    public function nearest(string $day): ?string
    {
        return $this->isDay($day) ? $day : ($this->previous($day) ?? $this->next($day));
    }

    /** @return list<string> the days of the week */
    public function week(string $day): array
    {
        $monday = self::monday($day);
        return array_values(array_filter(
            array_map(static fn(int $i): string => self::add($monday, $i), range(0, 6)),
            fn(string $d): bool => $this->isDay($d)
        ));
    }

    /** @return list<string> days with entries that no period covers */
    public function uncovered(): array
    {
        return array_values(array_filter(array_keys($this->used), fn(string $d): bool => !$this->inPeriod($d)));
    }
}
