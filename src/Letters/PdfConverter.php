<?php

declare(strict_types=1);

namespace SchoolAdministration\Letters;

/**
 * Converts DOCX/ODT to PDF with LibreOffice in headless mode
 * ("soffice --convert-to pdf"), if it is installed on the server.
 * Without LibreOffice the letters are offered as DOCX/ODT.
 */
final class PdfConverter
{
    private const CANDIDATES = ['/usr/bin/soffice', '/usr/local/bin/soffice', '/usr/bin/libreoffice', '/opt/libreoffice/program/soffice'];
    private const TIMEOUT = 300;

    public static function getBinary(): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        foreach (self::CANDIDATES as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        return null;
    }

    public static function isAvailable(): bool
    {
        return self::getBinary() !== null;
    }

    public function toPdf(string $bytes, string $extension): string
    {
        $binary = self::getBinary();
        if ($binary === null) {
            throw new \RuntimeException('LibreOffice is not available.');
        }
        $dir = sys_get_temp_dir() . '/xsa_pdf_' . bin2hex(random_bytes(8));
        mkdir($dir . '/profile', 0700, true);
        $in = $dir . '/letters.' . $extension;
        file_put_contents($in, $bytes);
        try {
            $process = proc_open(
                [$binary, '--headless', '--norestore', '-env:UserInstallation=file://' . $dir . '/profile', '--convert-to', 'pdf', '--outdir', $dir, $in],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $dir,
                ['HOME' => $dir, 'PATH' => '/usr/local/bin:/usr/bin:/bin']
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('LibreOffice could not be started.');
            }
            fclose($pipes[0]);
            $start = time();
            while (proc_get_status($process)['running']) {
                if (time() - $start > self::TIMEOUT) {
                    proc_terminate($process);
                    throw new \RuntimeException('LibreOffice took too long.');
                }
                usleep(100000);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $pdf = $dir . '/letters.pdf';
            if (!is_file($pdf)) {
                throw new \RuntimeException('LibreOffice did not create a PDF.');
            }
            return (string) file_get_contents($pdf);
        } finally {
            self::removeDir($dir);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
