<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Environment.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/GcmBudget.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Original key-management adapter. Existing GDE1 objects and identities remain unchanged.
// External key-management bridge; implementations must authenticate the wrapped key and context.
// A future AWS KMS adapter may call Decrypt with the configured encryption context.
interface ExternalMasterKeyProvider {
    public function unwrapMaster(#[\SensitiveParameter] string $wrapped, array $context): string;
}

final class KeyEnvelope {
    public static function fromExternal(
        ExternalMasterKeyProvider $provider,
        #[\SensitiveParameter] string $wrapped,
        array $context
    ): Aes256Gcm {
        return new Aes256Gcm($provider->unwrapMaster($wrapped, $context));
    }

    private const MAGIC = 'GDK1';
    private const PURPOSE = 'GrugletDB key envelope v1';

    private static function wrapper(#[\SensitiveParameter] string $kek): Aes256Gcm {
        if (strlen($kek) !== 32) throw new StorageError('KEK must contain 32 random bytes');
        return new Aes256Gcm(hash_hkdf('sha256', $kek, 32, 'GrugletDB KEK wrapping v1'));
    }

    public static function wrap(#[\SensitiveParameter] string $master, #[\SensitiveParameter] string $kek): string {
        if (strlen($master) !== 32) throw new StorageError('Master key must contain 32 random bytes');
        return self::MAGIC . self::wrapper($kek)->seal(self::PURPOSE, $master);
    }

    public static function unwrap(
        #[\SensitiveParameter] string $envelope,
        #[\SensitiveParameter] string $kek
    ): string {
        if (strlen($envelope) !== 68 || substr($envelope, 0, 4) !== self::MAGIC)
            throw new StorageError('Invalid key envelope');
        $master = self::wrapper($kek)->open(self::PURPOSE, substr($envelope, 4));
        if (strlen($master) !== 32) throw new StorageError('Invalid unwrapped key');
        return $master;
    }

    // Key files are regular private files on a trusted local filesystem. No stream wrappers.
    private static function readPrivate(string $path, int $length, ?int $maxLength = null): string {
        if (PHP_OS_FAMILY === 'Windows')
            throw new StorageError('Key envelopes require POSIX file permissions and are not supported on Windows');
        $maxLength ??= $length;
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || str_contains($path, '://'))
            throw new StorageError('Expected private regular key file');
        $f = @fopen($path, 'rb');
        if ($f === false) throw new StorageError('Cannot open key file');
        try {
            $st = fstat($f);
            if (
                $st === false
                    || ($st['mode'] & 0170000) !== 0100000
                    || ($st['mode'] & 0077) !== 0
                    || ($st['size'] < $length || $st['size'] > $maxLength)
            )
                throw new StorageError('Invalid key file permissions or length');
            $bytes = stream_get_contents($f, $maxLength + 1);
            if ($bytes === false || strlen($bytes) !== $st['size']) throw new StorageError('Invalid key file length');
            return $bytes;
        } finally {
            fclose($f);
        }
    }

    public static function fromFiles(string $envelope, string $kek): Aes256Gcm {
        return new Aes256Gcm(self::unwrap(self::readPrivate($envelope, 68), self::readPrivate($kek, 32)));
    }

    private static function syncDir(string $dir): void {
        $f = @fopen($dir, 'r');
        if ($f === false) throw new StorageError('Cannot open key directory for sync');
        try {
            if (!fsync($f)) throw new StorageError('Cannot sync key directory');
        } finally {
            fclose($f);
        }
    }

    // External envelope file only. Atomic no-clobber create and atomic replace for rewrap.
    // Administrative operations must be serialized by the operator (offline maintenance).
    private static function publish(string $path, #[\SensitiveParameter] string $bytes, bool $replace): void {
        $dir = realpath(dirname($path));
        if ($dir === false || !is_dir($dir) || is_link($path) || str_contains($path, '://'))
            throw new StorageError('Invalid envelope destination');
        $path = $dir . DIRECTORY_SEPARATOR . basename($path);
        if ($replace && !is_file($path)) throw new StorageError('Missing envelope');
        if (!$replace && file_exists($path)) throw new StorageError('Envelope already exists');
        $tmp = $dir . '/.grugletdb-key-' . bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $f = @fopen($tmp, 'xb');
        } finally {
            umask($mask);
        }
        if ($f === false) throw new StorageError('Cannot create private key temporary file');
        $published = false;
        try {
            if (!@chmod($tmp, 0600) || fwrite($f, $bytes) !== strlen($bytes) || !fflush($f) || !fsync($f))
                throw new StorageError('Cannot persist key envelope');
            $closed = fclose($f);
            $f = null;
            if (!$closed) throw new StorageError('Cannot close key envelope');
            if ($replace) {
                if (!@rename($tmp, $path)) throw new StorageError('Cannot replace key envelope');
            } else {
                if (!@link($tmp, $path))
                    throw new StorageError('Cannot create key envelope (already exists or link failed)');
            }
            $published = true;
            if (!$replace && !@unlink($tmp)) throw new StorageError('Cannot remove temporary key envelope');
            self::syncDir($dir);
        } catch (\Throwable $e) {
            if ($published)
                throw new StorageError(
                    'Envelope published; durability uncertain. Retain both KEKs and verify before retry.',
                    0,
                    $e
                );
            throw $e;
        } finally {
            if (is_resource($f)) fclose($f);
            if (file_exists($tmp)) @unlink($tmp);
        }
    }

    public static function create(string $envelope, string $kek, ?string $legacyMaster = null): void {
        $master = $legacyMaster === null ? random_bytes(32) : self::readPrivate($legacyMaster, 32);
        self::publish($envelope, self::wrap($master, self::readPrivate($kek, 32)), false);
    }

    public static function rotate(string $envelope, string $oldKek, string $newKek): void {
        $master = self::unwrap(self::readPrivate($envelope, 68), self::readPrivate($oldKek, 32));
        $next = self::wrap($master, self::readPrivate($newKek, 32));
        self::publish($envelope, $next, true);
    }

    /** External KMS ciphertext only. No overwrite; use a trusted private directory. */
    public static function createExternalFile(string $path, #[\SensitiveParameter] string $wrapped): void {
        if ($wrapped === '' || strlen($wrapped) > 6144) throw new StorageError('Invalid external key envelope');
        self::publish($path, $wrapped, false);
    }

    public static function readExternalFile(string $path, string $store): string {
        return self::readPrivate(self::outside($path, $store), 1, 6144);
    }

    private static function outside(string $path, string $store): string {
        $resolved = realpath($path);
        $db = realpath($store);
        if ($db === false) {
            $parent = realpath(dirname($store));
            if ($parent === false) throw new StorageError('Store parent must exist for key configuration');
            $db = $parent . DIRECTORY_SEPARATOR . basename($store);
        }
        if (
            $resolved === false
                || (
                    $db !== false
                        && (
                            $resolved === $db
                                || str_starts_with($resolved, rtrim($db, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
                        )
                )
        )
            throw new StorageError('Key material must exist outside the store');
        return $path;
    }

    public static function fromEnvironment(string $store, string $prefix = 'GRUGLETDB_'): ?EncryptionProvider {
        $read = static function (string $name) use ($prefix): ?string {
            $v = Environment::get($prefix . $name);
            if ($v === false) return null;
            if ($v === '') throw new StorageError('Empty encryption configuration: ' . $prefix . $name);
            return $v;
        };
        $raw = $read('KEY_FILE');
        $env = $read('KEY_ENVELOPE');
        $kek = $read('KEK_FILE');
        $budget = $read('GCM_BUDGET');
        if ($raw !== null) {
            if ($env !== null || $kek !== null)
                throw new StorageError('Choose raw key or envelope configuration, not both');
            $provider = new Aes256Gcm(self::readPrivate(self::outside($raw, $store), 32));
        } elseif ($env === null && $kek === null) {
            if ($budget !== null) throw new StorageError('Budget requires encryption');
            return null;
        } else {
            if ($env === null || $kek === null) throw new StorageError('Both envelope and KEK files are required');
            $provider = self::fromFiles(self::outside($env, $store), self::outside($kek, $store));
        }
        return $budget === null ? $provider : GcmBudget::openLedger($provider, self::outside($budget, $store));
    }
}

// Legacy PHP type names; native declarations above are authoritative.
