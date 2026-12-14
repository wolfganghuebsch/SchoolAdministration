<?php

declare(strict_types=1);

namespace SchoolAdministration\Hub\ClassGroups;

/**
 * Class names: suggestion from a group title and matching against the
 * class column of the data sources.
 */
final class ClassNames
{
    /**
     * Suggests the class name from a group title: the last word that
     * contains a digit ("Klasse EH 11a" -> "11a", "FKE24a Einzelhandel" ->
     * "FKE24a"), else the whole title.
     */
    public static function suggest(string $groupTitle): string
    {
        $title = trim($groupTitle);
        $words = preg_split('/\s+/u', $title) ?: [];
        foreach (array_reverse($words) as $word) {
            if (preg_match('/\d/u', $word)) {
                return trim($word, " \t,;:()[]");
            }
        }
        return $title;
    }

    /** Comparable form: lower case, without spaces, dots and dashes. */
    public static function normalize(string $name): string
    {
        return (string) preg_replace('/[\s.\-_]+/u', '', mb_strtolower(trim($name)));
    }

    /**
     * Classes of the data that no class group matches.
     *
     * @param list<string> $dataClasses  class values of the data rows
     * @param list<string> $groupClasses class names of the class groups
     * @return list<string> distinct, sorted
     */
    public static function unmatched(array $dataClasses, array $groupClasses): array
    {
        $known = [];
        foreach ($groupClasses as $name) {
            $known[self::normalize($name)] = true;
        }
        $result = [];
        foreach ($dataClasses as $class) {
            $key = self::normalize($class);
            if ($key !== '' && !isset($known[$key])) {
                $result[$key] = trim($class);
            }
        }
        natcasesort($result);
        return array_values($result);
    }
}
