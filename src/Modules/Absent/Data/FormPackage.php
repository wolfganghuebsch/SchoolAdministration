<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * Export file of one school form (ZIP): manifest.json with its export
 * template, the procedure steps (minors and adults), their field
 * assignments and the names of the Word files in "templates/". Holds no student, contact or school data
 * apart from the templates themselves.
 */
final class FormPackage
{
    public const FORMAT = 'xsa-absent-school-form';
    public const VERSION = 1;
    private const MAX_FILE = 20 * 1024 * 1024;
    private const MAX_STEPS = 50;

    /**
     * @param list<array{group: string, position: int, title: string, next_days: int, salutation?: string, fields: array<string, string>, template: array{file_name: string, bytes: string}|null}> $stages
     * @return string ZIP bytes
     */
    public static function build(string $formTitle, array $stages, ?ExportProfile $profile = null): string
    {
        $manifest = ['format' => self::FORMAT, 'version' => self::VERSION, 'title' => $formTitle, 'stages' => []];
        if ($profile !== null) {
            $manifest['export_template'] = $profile->toArray();
        }
        $files = [];
        foreach (array_values($stages) as $i => $stage) {
            $file = null;
            if ($stage['template'] !== null) {
                $extension = strtolower(pathinfo($stage['template']['file_name'], PATHINFO_EXTENSION));
                $file = sprintf('templates/%02d.%s', $i + 1, $extension);
                $files[$file] = $stage['template']['bytes'];
            }
            $manifest['stages'][] = [
                'group' => $stage['group'],
                'position' => $stage['position'],
                'title' => $stage['title'],
                'next_days' => $stage['next_days'],
                'salutation' => $stage['salutation'] ?? Stage::SAL_CHOOSE,
                'kind' => $stage['kind'] ?? Stage::KIND_LETTER,
                'contact_function' => $stage['contact_function'] ?? '',
                'fields' => $stage['fields'],
                'file' => $file,
                'file_name' => $stage['template']['file_name'] ?? null,
            ];
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_exp');
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('zip');
            }
            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            foreach ($files as $name => $bytes) {
                $zip->addFromString($name, $bytes);
            }
            $zip->close();
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Reads and checks an export file.
     *
     * @return array{title: string, profile: ?ExportProfile, stages: list<array{group: string, position: int, title: string, next_days: int, salutation?: string, fields: array<string, string>, template: array{file_name: string, bytes: string}|null}>}
     * @throws \InvalidArgumentException if it is no valid export file
     */
    public static function read(string $zipBytes): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_imp');
        file_put_contents($tmp, $zipBytes);
        $zip = new \ZipArchive();
        $open = false;
        try {
            if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
                throw new \InvalidArgumentException('no zip');
            }
            $open = true;
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (!is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT || (int) ($manifest['version'] ?? 0) > self::VERSION) {
                throw new \InvalidArgumentException('no export of a school form');
            }
            $title = trim(mb_substr((string) ($manifest['title'] ?? ''), 0, 255));
            $rawStages = is_array($manifest['stages'] ?? null) ? array_values($manifest['stages']) : [];
            if ($title === '' || count($rawStages) > self::MAX_STEPS) {
                throw new \InvalidArgumentException('invalid manifest');
            }
            $stages = [];
            foreach ($rawStages as $raw) {
                if (!is_array($raw) || !in_array($raw['group'] ?? '', Stage::GROUPS, true)) {
                    throw new \InvalidArgumentException('invalid step');
                }
                $template = null;
                $file = (string) ($raw['file'] ?? '');
                if ($file !== '') {
                    $fileName = basename((string) ($raw['file_name'] ?? $file));
                    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    $stat = $zip->statName($file);
                    if (!preg_match('#^templates/\d{2}\.(docx|odt)$#', $file) || !in_array($extension, ['docx', 'odt'], true)
                        || $stat === false || $stat['size'] > self::MAX_FILE) {
                        throw new \InvalidArgumentException('invalid template');
                    }
                    $template = ['file_name' => $fileName, 'bytes' => (string) $zip->getFromName($file)];
                }
                $fields = [];
                foreach ((array) ($raw['fields'] ?? []) as $name => $encoded) {
                    // unknown kinds become "leave empty"
                    $fields[mb_substr((string) $name, 0, 80)] = FieldAssignment::decode((string) $encoded)->encode();
                }
                $stages[] = [
                    'group' => (string) $raw['group'],
                    'position' => max(1, (int) ($raw['position'] ?? 1)),
                    'title' => trim(mb_substr((string) ($raw['title'] ?? ''), 0, 255)),
                    'next_days' => max(0, min(365, (int) ($raw['next_days'] ?? 0))),
                    'salutation' => in_array($raw['salutation'] ?? '', Stage::SALUTATIONS, true) ? (string) $raw['salutation'] : Stage::SAL_CHOOSE,
                    'kind' => in_array($raw['kind'] ?? '', Stage::KINDS, true) ? (string) $raw['kind'] : Stage::KIND_LETTER,
                    'contact_function' => trim(mb_substr((string) ($raw['contact_function'] ?? ''), 0, 100)),
                    'fields' => $fields,
                    'template' => $template,
                ];
            }
            usort($stages, static fn(array $a, array $b): int => [$a['group'], $a['position']] <=> [$b['group'], $b['position']]);
            $profile = isset($manifest['export_template']) ? ExportProfile::fromArray($manifest['export_template']) : null;
            return ['title' => $title, 'profile' => $profile, 'stages' => $stages];
        } finally {
            if ($open) {
                $zip->close();
            }
            @unlink($tmp);
        }
    }

    /** "Title", or "Title (Import)", "Title (Import 2)" … if taken. */
    public static function freeTitle(string $title, array $taken): string
    {
        $lower = array_map('mb_strtolower', $taken);
        if (!in_array(mb_strtolower($title), $lower, true)) {
            return $title;
        }
        for ($i = 1; ; $i++) {
            $candidate = $title . ($i === 1 ? ' (Import)' : ' (Import ' . $i . ')');
            if (!in_array(mb_strtolower($candidate), $lower, true)) {
                return $candidate;
            }
        }
    }
}
