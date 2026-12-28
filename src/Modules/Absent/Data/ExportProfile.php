<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Export template ("Export-Vorlage"): which column of a program's export
 * (e.g. BBS-Verwaltung, per school form) holds which field. Made by the
 * administration from a sample file (only its header is read).
 */
final class ExportProfile
{
    public const FORMAT = 'xsa-absent-export-template';
    public const VERSION = 1;

    /**
     * @param list<string>               $header   columns of the sample file
     * @param array<string, string|null> $map      field => column
     * @param array<string, string>      $examples column => example value, typed by hand (never from a file)
     */
    public function __construct(
        public readonly int $id,
        public string $title,
        public array $header,
        public array $map,
        public array $examples = []
    ) {
    }

    /** A new export template with the suggestion from the usual column names. */
    public static function suggested(string $title, array $header): self
    {
        return new self(0, $title, array_values($header), ImportProfile::map($header));
    }

    /**
     * Mapping for an uploaded file: the template's column where the file has
     * it; a field whose column is missing gets the usual column name if the
     * file has one (e.g. "Vorname"), else stays empty (the class may choose
     * one by hand, $saved).
     *
     * @param list<string>               $header columns of the uploaded file
     * @param array<string, string|null> $saved  field => column chosen for the class
     * @return array<string, string|null>
     */
    public function mapFor(array $header, array $saved = []): array
    {
        $map = [];
        $usual = ImportProfile::map($header);
        foreach (ImportProfile::fields() as $field) {
            $chosen = $saved[$field] ?? null;
            $column = $this->map[$field] ?? null;
            $map[$field] = match (true) {
                $chosen !== null && $chosen !== '' && in_array($chosen, $header, true) => $chosen,
                $column !== null && in_array($column, $header, true) => $column,
                // a value added by hand wins over a guess by name
                in_array(ImportProfile::MANUAL . $field, $header, true) => ImportProfile::MANUAL . $field,
                default => $usual[$field] ?? null,
            };
        }
        return $map;
    }

    /** @return list<string> columns of the template the file does not have */
    public function missingIn(array $header): array
    {
        $columns = array_values(array_filter($this->map, static fn(?string $c): bool => $c !== null && $c !== ''));
        return array_values(array_unique(array_diff($columns, $header)));
    }

    /** @return array{format: string, version: int, title: string, header: list<string>, map: array<string, string|null>} */
    public function toArray(): array
    {
        return ['format' => self::FORMAT, 'version' => self::VERSION, 'title' => $this->title, 'header' => $this->header, 'map' => $this->map, 'examples' => $this->examples];
    }

    /** @throws \InvalidArgumentException if it is no export template */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || (int) ($data['version'] ?? 0) > self::VERSION) {
            throw new \InvalidArgumentException('no export template');
        }
        $title = trim(mb_substr((string) ($data['title'] ?? ''), 0, 255));
        $header = array_slice(array_values(array_map(static fn($c): string => mb_substr(trim((string) $c), 0, 255), (array) ($data['header'] ?? []))), 0, 500);
        if ($title === '' || $header === []) {
            throw new \InvalidArgumentException('invalid export template');
        }
        $map = [];
        foreach (ImportProfile::fields() as $field) {
            $column = $data['map'][$field] ?? null;
            $map[$field] = is_string($column) && in_array($column, $header, true) ? $column : null;
        }
        return new self(0, $title, $header, $map, self::cleanExamples($data['examples'] ?? [], $header));
    }

    /**
     * @param list<string> $header
     * @return array<string, string> column => example (only columns of the header, short)
     */
    public static function cleanExamples(mixed $examples, array $header): array
    {
        $clean = [];
        foreach (is_array($examples) ? $examples : [] as $column => $value) {
            if (in_array((string) $column, $header, true) && is_scalar($value) && trim((string) $value) !== '') {
                $clean[(string) $column] = mb_substr(trim((string) $value), 0, 255);
            }
        }
        return $clean;
    }
}
