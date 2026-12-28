<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\Absent\Data;

/**
 * ZIP for revising the Word templates of a school form outside the plugin
 * (e.g. with Claude): every step's template as "M1 - <name>.docx" (M =
 * minors, V = adults, number = position) plus the instructions. The
 * revised ZIP comes back with the same names; read() finds the step of
 * every file by that prefix.
 */
final class RevisionPackage
{
    public const INSTRUCTIONS = 'ANLEITUNG.txt';
    private const PREFIX = [Stage::MINOR => 'M', Stage::ADULT => 'V'];
    private const MAX_FILES = 100;

    /** "M1 - BFS_1.docx" */
    public static function fileName(string $group, int $position, string $originalName): string
    {
        $base = trim((string) preg_replace('/[\\\\\/:*?"<>|]+/', '_', pathinfo($originalName, PATHINFO_FILENAME)));
        return (self::PREFIX[$group] ?? 'M') . $position . ' - ' . ($base !== '' ? $base : 'Vorlage') . '.docx';
    }

    /** @param array<string, string> $files file name => bytes */
    public static function build(array $files, string $instructions): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_rev');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString(self::INSTRUCTIONS, $instructions);
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);
        return $bytes;
    }

    /**
     * Word files of a revised ZIP with their step; other files are listed
     * as ignored. Folders inside the ZIP do not matter.
     *
     * @return array{files: list<array{group: string, position: int, name: string, bytes: string}>, ignored: list<string>}
     */
    public static function read(string $zipBytes): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_rev');
        file_put_contents($tmp, $zipBytes);
        $zip = new \ZipArchive();
        $files = [];
        $ignored = [];
        try {
            if ($zipBytes === '' || $zip->open($tmp) !== true) {
                throw new \InvalidArgumentException('not a zip');
            }
            for ($i = 0; $i < min($zip->numFiles, self::MAX_FILES); $i++) {
                $path = (string) $zip->getNameIndex($i);
                $name = basename($path);
                if (str_ends_with($path, '/') || str_starts_with($path, '__MACOSX') || str_starts_with($name, '.') || $name === self::INSTRUCTIONS) {
                    continue;
                }
                $step = self::step($name);
                $bytes = (string) $zip->getFromIndex($i);
                if ($step === null || !self::isDocx($bytes)) {
                    $ignored[] = $name;
                    continue;
                }
                $files[] = ['group' => $step[0], 'position' => $step[1], 'name' => $name, 'bytes' => $bytes];
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        return ['files' => $files, 'ignored' => $ignored];
    }

    /** @return array{0: string, 1: int}|null group and position from "M1 - …docx" / "V2 - …docx" */
    public static function step(string $name): ?array
    {
        if (!preg_match('/^([MV])(\d{1,2})\s*-.*\.docx$/iu', $name, $m)) {
            return null;
        }
        return [strtoupper($m[1]) === 'V' ? Stage::ADULT : Stage::MINOR, (int) $m[2]];
    }

    private static function isDocx(string $bytes): bool
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'xsa_rev');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $ok = $zip->open($tmp) === true && $zip->locateName('word/document.xml') !== false;
        if ($ok) {
            $zip->close();
        }
        @unlink($tmp);
        return $ok;
    }
}
