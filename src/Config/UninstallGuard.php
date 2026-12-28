<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/** Uninstalling the plugin drops its tables. With data in them this works only for an hour after it was allowed in Administration › System. */
final class UninstallGuard
{
    public const SETTING = 'uninstall_until';
    public const SECONDS = 3600;

    public function __construct(private readonly \ilDBInterface $db, private readonly Settings $settings = new Settings())
    {
    }

    public function mayUninstall(int $now): bool
    {
        return $now <= $this->allowedUntil() || !$this->hasData();
    }

    /** 0: not allowed. */
    public function allowedUntil(): int
    {
        return (int) $this->settings->get(self::SETTING, '0');
    }

    public function allow(int $now): void
    {
        $this->settings->set(self::SETTING, (string) ($now + self::SECONDS));
    }

    public function forbid(): void
    {
        $this->settings->set(self::SETTING, '0');
    }

    /** Is there an entry of a module or a list of students? */
    private function hasData(): bool
    {
        foreach (['xsa_entry', 'xsa_school_student'] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->setLimit(1);
                if ($this->db->fetchAssoc($this->db->query('SELECT 1 one FROM ' . $table)) !== null) {
                    return true;
                }
            }
        }
        return false;
    }
}
