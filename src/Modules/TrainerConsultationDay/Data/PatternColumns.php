<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * Columns and choices of a field mapping pattern built in the plugin
 * administration (without an entry and its data).
 */
final class PatternColumns
{
    /**
     * Column names typed in: one per line (also ";" or tab separated),
     * trimmed, without empty and duplicate names (case does not matter).
     *
     * @return list<string>
     */
    public static function parse(string $text): array
    {
        return self::unique(preg_split('/\R|;|\t/u', $text) ?: []);
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    public static function unique(array $names): array
    {
        $columns = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
            $key = HeaderCheck::key($name);
            if ($key !== '' && !isset($columns[$key])) {
                $columns[$key] = $name;
            }
        }
        return array_values($columns);
    }

    /**
     * The columns a pattern uses (fields and "one letter per"), in order.
     *
     * @param array<string, string> $patternMap
     * @return list<string>
     */
    public static function of(array $patternMap): array
    {
        return self::unique(array_values(array_map('strval', $patternMap)));
    }

    /**
     * Field key per column of a pattern (column key => field key).
     *
     * @param array<string, string> $patternMap
     * @return array<string, string>
     */
    public static function assigned(array $patternMap): array
    {
        $assigned = [];
        foreach (PlaceholderMapRepository::fromPatternMap($patternMap)['map'] as $key => $column) {
            $column = HeaderCheck::key((string) $column);
            if ($column !== '') {
                $assigned[$column] ??= (string) $key;
            }
        }
        return $assigned;
    }

    /**
     * The pattern map of the choices. Fields of $previous that the form does
     * not show (other templates) are kept; a field chosen for two columns
     * keeps the first.
     *
     * @param list<string> $columns
     * @param array<int, string> $choices column index => field key ('' = none)
     * @param list<string> $fieldKeys keys shown in the form
     * @param list<string> $emailKeys keys of the e-mail fields of the letter
     * @param array<string, string> $previous pattern map before editing
     * @return array<string, string>
     */
    public static function build(array $columns, array $choices, ?string $group, array $fieldKeys, array $emailKeys, array $previous = []): array
    {
        $map = PlaceholderMapRepository::fromPatternMap($previous)['map'];
        foreach ([...$fieldKeys, PlaceholderMapping::EMAIL] as $key) {
            $map[$key] = '';
        }
        foreach ($columns as $index => $column) {
            $key = $choices[$index] ?? '';
            if ($key !== '' && array_key_exists($key, $map) && $map[$key] === '') {
                $map[$key] = $column;
            }
        }
        $map = PlaceholderMapping::shareEmail($map, $emailKeys);
        $group = $group !== null && in_array($group, $columns, true) ? $group : null;
        return PlaceholderMapRepository::toPatternMap(['map' => $map, 'group' => $group]);
    }
}
