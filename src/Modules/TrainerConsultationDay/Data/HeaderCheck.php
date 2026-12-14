<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\TrainerConsultationDay\Data;

/**
 * All files of an entry must have the same columns (order does not
 * matter, names are compared without case and surrounding spaces).
 */
final class HeaderCheck
{
    public static function key(string $columnName): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $columnName)));
    }

    /**
     * @param list<string> $reference
     * @param list<string> $header
     * @return array{missing: list<string>, extra: list<string>} columns of the reference missing in the file / additional ones
     */
    public static function compare(array $reference, array $header): array
    {
        $ref = [];
        foreach ($reference as $name) {
            $ref[self::key($name)] = $name;
        }
        $own = [];
        foreach ($header as $name) {
            $own[self::key($name)] = $name;
        }
        unset($ref[''], $own['']);
        return [
            'missing' => array_values(array_diff_key($ref, $own)),
            'extra' => array_values(array_diff_key($own, $ref)),
        ];
    }

    /** @param list<string> $reference @param list<string> $header */
    public static function matches(array $reference, array $header): bool
    {
        $diff = self::compare($reference, $header);
        return $diff['missing'] === [] && $diff['extra'] === [];
    }
}
