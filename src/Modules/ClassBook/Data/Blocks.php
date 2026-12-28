<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Data;

/**
 * The lessons of a day as set in the administration: hours 1 to n, each
 * with optional times; an hour joined with the one before makes a double
 * hour. A block is stored by its hours ("1-2", "7-7"), never by its position,
 * so entries stay right after the administration changes the hours.
 */
final class Blocks
{
    public const MAX_HOURS = 14;
    public const DEFAULT_HOURS = 8;

    /** @param array<int, array{start: string, end: string, join: bool}> $hours hour => times, joined with the hour before */
    public function __construct(public readonly array $hours)
    {
    }

    /** Default: 1st to 8th hour as four double hours, without times. */
    public static function defaults(int $count = self::DEFAULT_HOURS): self
    {
        $hours = [];
        for ($h = 1; $h <= $count; $h++) {
            $hours[$h] = ['start' => '', 'end' => '', 'join' => $h % 2 === 0];
        }
        return new self($hours);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || $data === []) {
            return self::defaults();
        }
        return self::clean(array_values($data));
    }

    /** @param list<mixed> $rows first row = 1st hour */
    public static function clean(array $rows): self
    {
        $hours = [];
        foreach (array_slice($rows, 0, self::MAX_HOURS) as $i => $row) {
            $row = is_array($row) ? $row : [];
            $hours[$i + 1] = [
                'start' => self::time($row['start'] ?? ''),
                'end' => self::time($row['end'] ?? ''),
                'join' => $i > 0 && (bool) ($row['join'] ?? false),
            ];
        }
        return $hours === [] ? self::defaults() : new self($hours);
    }

    public function toJson(): string
    {
        return (string) json_encode(array_values($this->hours));
    }

    /** "8:00" or "08:00" as "08:00", anything else empty. */
    private static function time(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($value), $m)) {
            return '';
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** @return array<string, array{start: string, end: string}> block key => times */
    public function all(): array
    {
        $blocks = [];
        $from = 0;
        foreach ($this->hours as $h => $hour) {
            if (!$hour['join'] || $from === 0) {
                $from = $h;
                $start = $hour['start'];
            } else {
                unset($blocks[$from . '-' . ($h - 1)]);
            }
            $blocks[$from . '-' . $h] = ['start' => $start ?? '', 'end' => $hour['end']];
        }
        return $blocks;
    }

    public static function isKey(string $key): bool
    {
        return preg_match('/^(\d{1,2})-(\d{1,2})$/', $key, $m) === 1 && (int) $m[1] >= 1 && (int) $m[1] <= (int) $m[2];
    }

    /** "1-2" => "1./2.", "3-3" => "3.", "1-3" => "1.–3." */
    public static function label(string $key): string
    {
        [$from, $to] = array_map('intval', explode('-', $key . '-0'));
        if ($from === $to) {
            return $from . '.';
        }
        return $from . '.' . ($to === $from + 1 ? '/' : '–') . $to . '.';
    }

    /** "8:00 – 9:30", empty without both times. */
    public static function times(array $block): string
    {
        return $block['start'] !== '' && $block['end'] !== '' ? ltrim($block['start'], '0') . ' – ' . ltrim($block['end'], '0') : '';
    }

    /**
     * The blocks of a day in order: those of the administration and those
     * the day already has entries for.
     *
     * @param list<string> $used
     * @return array<string, array{start: string, end: string}>
     */
    public function forDay(array $used): array
    {
        $blocks = $this->all();
        foreach ($used as $key) {
            $blocks[$key] ??= ['start' => '', 'end' => ''];
        }
        uksort($blocks, static fn($a, $b): int => array_map('intval', explode('-', (string) $a)) <=> array_map('intval', explode('-', (string) $b)));
        return $blocks;
    }

    /** The block running at a time ("H:i"), else the next one of the day, null without times or after the last. */
    public function at(string $time): ?string
    {
        foreach ($this->all() as $key => $block) {
            if ($block['end'] !== '' && $time <= $block['end']) {
                return (string) $key;
            }
        }
        return null;
    }
}
