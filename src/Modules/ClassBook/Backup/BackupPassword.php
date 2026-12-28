<?php

declare(strict_types=1);

namespace SchoolAdministration\Modules\ClassBook\Backup;

/**
 * The password of a teacher for her backups (user messages 2026-12-27,
 * "das passwort kann man speichern", "aber als klartext ist auch scheiße").
 * One per person for all her classes. Stored encrypted as a preference of
 * her account, because the monthly mail needs it; the key lies in a file of
 * the ILIAS data directory, outside the database and the web directory. It
 * is never shown, mailed or logged. Nobody can read an old backup without it.
 */
final class BackupPassword
{
    public const PREF = 'xsa_backup_pw';
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 100;
    /** She wants no backup by mail and is not asked again. */
    private const DECLINED = 'off';
    /** .txt: ILIAS renames files with an ending it does not know. */
    private const KEY_FILE = 'xsa/backup_key.txt';

    public function __construct(private readonly \ILIAS\Filesystem\Filesystem $storage)
    {
    }

    public static function create(): self
    {
        global $DIC;
        return new self($DIC->filesystem()->storage());
    }

    /** '' or the language variable of what is wrong. Only signs every ZIP program reads the same way. */
    public static function problem(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $repeated): string
    {
        return match (true) {
            preg_match('/^[\x21-\x7E]([\x20-\x7E]*[\x21-\x7E])?$/', $password) !== 1 && $password !== '' => 'cb_backup_pw_signs',
            strlen($password) < self::MIN_LENGTH || strlen($password) > self::MAX_LENGTH => 'cb_backup_pw_short',
            $password !== $repeated => 'cb_backup_pw_differs',
            default => '',
        };
    }

    public function set(int $userId, #[\SensitiveParameter] string $password): void
    {
        \ilObjUser::_writePref($userId, self::PREF, $this->encrypt($userId, $password));
        if ($this->get($userId) !== $password) {
            throw new \RuntimeException('The password for the backup cannot be stored: is the ILIAS data directory writable?');
        }
    }

    /** Deletes the password. */
    public function decline(int $userId): void
    {
        \ilObjUser::_writePref($userId, self::PREF, self::DECLINED);
    }

    public function hasDeclined(int $userId): bool
    {
        return \ilObjUser::_lookupPref($userId, self::PREF) === self::DECLINED;
    }

    public function isSet(int $userId): bool
    {
        return $this->get($userId) !== null;
    }

    /** null: none, or it can no longer be read (key file lost) and has to be set again. */
    public function get(int $userId): ?string
    {
        $stored = (string) \ilObjUser::_lookupPref($userId, self::PREF);
        return $stored === '' || $stored === self::DECLINED ? null : $this->decrypt($userId, $stored);
    }

    /** Bound to the person: a value copied to another account cannot be read there. */
    public function encrypt(int $userId, #[\SensitiveParameter] string $password): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, (string) $userId, $nonce, $this->key(true)));
    }

    public function decrypt(int $userId, string $stored): ?string
    {
        $key = $this->key(false);
        $raw = base64_decode($stored, true);
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($key === '' || $raw === false || strlen($raw) <= $n) {
            return null;
        }
        $password = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $n), (string) $userId, substr($raw, 0, $n), $key);
        return $password === false ? null : $password;
    }

    /** @return string '' if there is none (or a broken one) and none may be made */
    private function key(bool $make): string
    {
        $key = $this->storage->has(self::KEY_FILE) ? base64_decode(trim($this->storage->read(self::KEY_FILE)), true) : '';
        if (is_string($key) && strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            return $key;
        }
        if (!$make) {
            return '';
        }
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $this->storage->put(self::KEY_FILE, base64_encode($key));
        return $key;
    }
}
