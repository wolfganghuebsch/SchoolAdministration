<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

/** A ZIP whose files are encrypted with AES-256. Old Windows ZIP encryption would open without a program, but is broken. */
final class BackupZip
{
    /** @param array<string, string> $files name => content; the names stay readable without the password */
    public static function bytes(array $files, #[\SensitiveParameter] string $password): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xsa_cb');
        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('The ZIP could not be created.');
            }
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
                if (!$zip->setEncryptionName($name, \ZipArchive::EM_AES_256, $password)) {
                    // never hand out a file without protection
                    throw new \RuntimeException('This server cannot encrypt ZIP files.');
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException('The ZIP could not be written.');
            }
            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}
