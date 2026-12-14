<?php

declare(strict_types=1);

namespace SchoolAdministration\Config;

/**
 * Scalar plugin settings, stored in the ILIAS settings table (module "xsa_config").
 */
final class Settings
{
    public const MODULE = 'xsa_config';

    private \ilSetting $setting;

    public function __construct(?\ilSetting $setting = null)
    {
        $this->setting = $setting ?? new \ilSetting(self::MODULE);
    }

    public function has(string $key): bool
    {
        return $this->setting->get($key, null) !== null;
    }

    public function get(string $key, string $default = ''): string
    {
        return (string) $this->setting->get($key, $default);
    }

    public function set(string $key, string $value): void
    {
        $this->setting->set($key, $value);
    }

    public function getInt(string $key, int $default = 0): int
    {
        return $this->has($key) ? (int) $this->get($key) : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        return $this->has($key) ? $this->get($key) === '1' : $default;
    }

    public function setBool(string $key, bool $value): void
    {
        $this->set($key, $value ? '1' : '0');
    }

    /** @return list<int> */
    public function getIntList(string $key): array
    {
        $value = json_decode($this->get($key, '[]'), true);
        return is_array($value) ? array_values(array_map('intval', $value)) : [];
    }

    /** @param list<int> $values */
    public function setIntList(string $key, array $values): void
    {
        $this->set($key, json_encode(array_values(array_unique(array_map('intval', $values)))));
    }

    /** @return array<string, mixed> */
    public function getArray(string $key): array
    {
        $value = json_decode($this->get($key, '{}'), true);
        return is_array($value) ? $value : [];
    }

    public function setArray(string $key, array $value): void
    {
        $this->set($key, json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    public function deleteAll(): void
    {
        $this->setting->deleteAll();
    }
}
