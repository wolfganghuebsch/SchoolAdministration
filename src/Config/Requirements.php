<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

use SchoolAdministration\Cron\BookingMailsJob;
use SchoolAdministration\Cron\DeleteSourcesJob;
use SchoolAdministration\Letters\PdfConverter;

/**
 * Checks what the plugin needs on the server and in ILIAS, so the
 * administration (System) can show what is missing and how to install it.
 * Package names are those of Debian and Ubuntu.
 */
final class Requirements
{
    /** Packages for the PDF of the letters (LibreOffice plus the fonts of common Word templates). */
    public const OFFICE_PACKAGES = 'libreoffice-writer-nogui fonts-crosextra-carlito fonts-crosextra-caladea fonts-liberation';

    /**
     * @return list<array{group: string, name: string, where: string, purpose: string, required: bool, found: bool}>
     *         group: server | ilias; purpose: language variable
     */
    public static function check(?\ilDBInterface $db = null, ?\ilSetting $settings = null): array
    {
        global $DIC;
        $db ??= $DIC->database();
        $settings ??= $DIC->settings();
        $retention = new RetentionService(new Settings(), $db);
        $cronActive = static function (string $id) use ($retention): bool {
            $status = $retention->getCronStatus($id);
            return $status !== null && (int) $status['job_status'] === 1;
        };
        return [
            self::row('server', 'PHP zip', 'php-zip', 'sys_purpose_zip', true, extension_loaded('zip')),
            self::row('server', 'PHP mbstring', 'php-mbstring', 'sys_purpose_mbstring', true, extension_loaded('mbstring')),
            self::row('server', 'PHP iconv', 'php (iconv)', 'sys_purpose_iconv', false, function_exists('iconv')),
            self::row('server', 'PhpSpreadsheet', 'ILIAS', 'sys_purpose_spreadsheet', true,
                class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)),
            self::row('server', 'proc_open', 'php.ini (disable_functions)', 'sys_purpose_proc_open', false, function_exists('proc_open')),
            self::row('server', 'soffice', self::OFFICE_PACKAGES, 'sys_purpose_soffice', false, PdfConverter::isAvailable()),
            self::row('ilias', 'Cron: ' . BookingMailsJob::ID, 'sys_where_cron', 'sys_purpose_cron_booking', true,
                $cronActive(BookingMailsJob::ID)),
            self::row('ilias', 'Cron: ' . DeleteSourcesJob::ID, 'sys_where_cron', 'sys_purpose_cron_delete', true,
                $cronActive(DeleteSourcesJob::ID)),
            self::row('ilias', 'mail_allow_external', 'sys_where_mail', 'sys_purpose_external_mail', false,
                (bool) $settings->get('mail_allow_external', '0')),
        ];
    }

    /**
     * Debian/Ubuntu packages of missing programs (only those installed with apt).
     *
     * @param list<array{group: string, name: string, where: string, purpose: string, required: bool, found: bool}> $rows
     * @return list<string>
     */
    public static function missingPackages(array $rows): array
    {
        $packages = [];
        foreach ($rows as $row) {
            if (!$row['found'] && $row['group'] === 'server' && preg_match('/^[a-z0-9][a-z0-9 .+-]*$/', $row['where'])) {
                $packages[] = $row['where'];
            }
        }
        return array_values(array_unique($packages));
    }

    /** @return array{group: string, name: string, where: string, purpose: string, required: bool, found: bool} */
    private static function row(string $group, string $name, string $where, string $purpose, bool $required, bool $found): array
    {
        return ['group' => $group, 'name' => $name, 'where' => $where, 'purpose' => $purpose, 'required' => $required, 'found' => $found];
    }
}
