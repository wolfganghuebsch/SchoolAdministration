<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Procedure;

/**
 * Days of absence typed by the teacher, e.g. "03.11., 04.11.–06.11.,
 * 10.11.2026". Separated by comma, semicolon or line; a range with "-",
 * "–" or "bis" counts its school days (Monday to Friday). A date without
 * year gets the year that puts it on or before the reference day (the
 * letter date). Unreadable parts are reported, never guessed.
 */
final class AbsenceDays
{
    /** @var list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> */
    public readonly array $ranges;
    /** @var list<string> */
    public readonly array $invalid;

    public function __construct(string $text, \DateTimeImmutable $reference)
    {
        $ranges = [];
        $invalid = [];
        foreach (preg_split('/[,;\n\r]+/u', $text) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $bounds = preg_split('/\s*(?:–|—|-|\bbis\b)\s*/u', $part) ?: [];
            $bounds = array_values(array_filter(array_map('trim', $bounds), static fn(string $b): bool => $b !== ''));
            if (count($bounds) === 1) {
                $day = self::date($bounds[0], $reference);
                if ($day !== null) {
                    $ranges[] = [$day, $day];
                } else {
                    $invalid[] = $part;
                }
                continue;
            }
            $to = count($bounds) === 2 ? self::date($bounds[1], $reference) : null;
            $from = $to !== null ? self::date($bounds[0], $to) : null;
            // a range is never longer than a few weeks (else it was typed the wrong way round)
            if ($from === null || $to === null || $from > $to || $from->diff($to)->days > 62) {
                $invalid[] = $part;
                continue;
            }
            $ranges[] = [$from, $to];
        }
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $this->ranges = $ranges;
        $this->invalid = $invalid;
    }

    /** Number of days: single dates count once, ranges count their school days; a day is counted once. */
    public function count(): int
    {
        $days = [];
        foreach ($this->ranges as [$from, $to]) {
            if ($from == $to) {
                $days[$from->format('Y-m-d')] = true;
                continue;
            }
            for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                if ((int) $d->format('N') <= 5) {
                    $days[$d->format('Y-m-d')] = true;
                }
            }
        }
        return count($days);
    }

    /** "03.11.2026, 04.11.2026 – 06.11.2026" in the given date format. */
    public function text(string $format = 'd.m.Y'): string
    {
        return implode(', ', array_map(
            static fn(array $r): string => $r[0] == $r[1] ? $r[0]->format($format) : $r[0]->format($format) . ' – ' . $r[1]->format($format),
            $this->ranges
        ));
    }

    /** "3.11.", "03.11.26", "03.11.2026"; a missing year: the latest year on or before $reference. */
    private static function date(string $value, \DateTimeImmutable $reference): ?\DateTimeImmutable
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.?(\d{2}|\d{4})?$/', trim($value), $m)) {
            return null;
        }
        $day = (int) $m[1];
        $month = (int) $m[2];
        if (($m[3] ?? '') !== '') {
            $year = (int) $m[3];
            $year += $year < 100 ? 2000 : 0;
        } else {
            $year = (int) $reference->format('Y');
            if (sprintf('%02d-%02d', $month, $day) > $reference->format('m-d')) {
                $year--;
            }
        }
        return checkdate($month, $day, $year) ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)) : null;
    }
}
