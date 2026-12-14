<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

use SchoolAdministration\Import\StandardField;

/**
 * A saved field mapping that can be loaded into any entry: placeholder
 * ("ph:<key>") => column name and the grouping column ("@group"), see
 * PlaceholderMapRepository::toPatternMap(). Private to its owner or
 * school-wide; at most one school-wide pattern is the default.
 *
 * A pattern is identified by its normalized mapping (hash): two patterns
 * with the same columns and fields are duplicates, whatever their names.
 */
final class MappingPattern
{
    /** @param array<string, string> $map normalized, see normalize() */
    public function __construct(
        public readonly int $id,
        public string $title,
        public readonly int $owner,
        public bool $school,
        public bool $isDefault,
        public readonly array $map,
        public readonly int $created
    ) {
    }

    public function hash(): string
    {
        return self::hashOf($this->map);
    }

    /**
     * Keys and column names lower-case and trimmed ('' = none), sorted by key.
     *
     * @param array<string, StandardField|string|null> $map
     * @return array<string, string>
     */
    public static function normalize(array $map): array
    {
        $normalized = [];
        foreach ($map as $column => $field) {
            $key = HeaderCheck::key((string) $column);
            if ($key === '') {
                continue;
            }
            $normalized[$key] = $field instanceof StandardField ? $field->value : HeaderCheck::key((string) ($field ?? ''));
        }
        ksort($normalized, SORT_STRING);
        return $normalized;
    }

    /** @param array<string, StandardField|string|null> $map */
    public static function hashOf(array $map): string
    {
        return sha1((string) json_encode(self::normalize($map), JSON_UNESCAPED_UNICODE));
    }

    /**
     * The pattern among $patterns with the same mapping, null if none.
     *
     * @param list<MappingPattern> $patterns
     */
    public static function findDuplicate(array $patterns, string $hash, int $exceptId = 0): ?self
    {
        foreach ($patterns as $pattern) {
            if ($pattern->id !== $exceptId && $pattern->hash() === $hash) {
                return $pattern;
            }
        }
        return null;
    }

    /** True if every column the pattern uses exists in the header (case does not matter). */
    public function fits(array $header): bool
    {
        $columns = array_flip(array_map([HeaderCheck::class, 'key'], $header));
        foreach ($this->map as $column) {
            if ($column !== '' && !isset($columns[$column])) {
                return false;
            }
        }
        return true;
    }

    /**
     * School-wide pattern that is fixed for an entry with this header: the
     * default if it fits, else the first fitting one (default first, then
     * by title, as the repository sorts them).
     *
     * @param list<MappingPattern> $patterns
     * @param list<string> $header
     */
    public static function pick(array $patterns, array $header): ?self
    {
        foreach ($patterns as $pattern) {
            if ($pattern->school && $pattern->map !== [] && $pattern->fits($header)) {
                return $pattern;
            }
        }
        return null;
    }

    /**
     * What the pattern fixes for an entry and the entry has not chosen yet:
     * field key => column (real column name of the header), and the
     * grouping column if the entry has none. These are never guessed.
     *
     * @param array<string, string> $saved saved choices of the entry (key => column, '' = none)
     * @param list<string> $header
     * @return array{map: array<string, string>, group: ?string}
     */
    public function fixedFor(array $saved, ?string $savedGroup, array $header): array
    {
        $columns = [];
        foreach ($header as $column) {
            $columns[HeaderCheck::key($column)] ??= $column;
        }
        $own = $this->toSaved();
        $map = [];
        foreach ($own['map'] as $key => $column) {
            if ($column !== '' && isset($columns[$column]) && !array_key_exists($key, $saved)) {
                $map[$key] = $columns[$column];
            }
        }
        $group = $savedGroup === null && $own['group'] !== null ? ($columns[$own['group']] ?? null) : null;
        return ['map' => $map, 'group' => $group];
    }

    /** @return array{map: array<string, string>, group: ?string} as PlaceholderMapRepository::get() */
    public function toSaved(): array
    {
        return PlaceholderMapRepository::fromPatternMap($this->map);
    }
}
