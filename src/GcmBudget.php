<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Storage.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Optional local accounting for fresh AES-GCM domains. Not a distributed nonce service.
final class GcmBudget implements EncryptionProvider {
    private const MAX_CALLS = 16777216;
    private const MAX_BYTES = 1099511627776;
    private string $path;
    private int $reservedCalls = 0, $reservedBytes = 0, $reservationPid = 0;
    private int $batchCalls = 1, $batchBytes = 0;

    private function __construct(private Aes256Gcm $provider, string $path) {
        if (PHP_OS_FAMILY === 'Windows')
            throw new StorageError(
                'The GCM budget ledger requires POSIX file permissions and is not supported on Windows'
            );
        $dir = realpath(dirname($path));
        if ($dir === false || str_contains($path, '://') || is_link($path))
            throw new StorageError('Invalid budget path');
        $this->path = $dir . '/' . basename($path);
    }

    public static function openLedger(
        Aes256Gcm $provider,
        string $path,
        int $batchCalls = 1,
        int $batchBytes = 0
    ): self {
        if ($batchCalls < 1 || $batchCalls > 4096 || $batchBytes < 0 || $batchBytes > 1073741824)
            throw new StorageError('Invalid GCM reservation size');
        $self = new self($provider, $path);
        $self->status();
        $self->batchCalls = $batchCalls;
        $self->batchBytes = $batchBytes;
        return $self;
    }

    private function __clone() {}

    public function __serialize(): array {
        throw new \LogicException('Budget cannot be serialized');
    }

    public function __unserialize(array $data): void {
        throw new \LogicException('Budget cannot be unserialized');
    }

    public function __debugInfo(): array {
        return ['provider' => 'budgeted AES-256-GCM', 'domain' => $this->domain()];
    }

    public function domain(): string {
        return $this->provider->domain();
    }

    public function objectId(string $bytes): string {
        return $this->provider->objectId($bytes);
    }

    public function open(string $purpose, string $envelope): string {
        return $this->provider->open($purpose, $envelope);
    }

    public function seal(string $purpose, #[\SensitiveParameter] string $bytes): string {
        if (strlen($bytes) > 67108864) throw new StorageError('Budgeted encryption payload limit');
        $n = strlen($bytes);
        $pid = getmypid();
        if ($pid === false) throw new StorageError('Cannot identify encryption process');
        // A fork must never inherit usable reservations. Unused capacity is burned.
        if ($this->reservationPid !== $pid) {
            $this->reservedCalls = $this->reservedBytes = 0;
            $this->reservationPid = $pid;
        }
        if ($this->reservedCalls === 0 || $n > $this->reservedBytes) {
            [$calls, $size] = $this->locked(function () use ($n) {
                $s = $this->read();
                $calls = min($this->batchCalls, $s['limit_calls'] - $s['calls']);
                $size = min(max($n, $this->batchBytes), $s['limit_bytes'] - $s['bytes']);
                if ($calls < 1 || $size < $n) throw new StorageError('AES-GCM budget exhausted');
                $s['calls'] += $calls;
                $s['bytes'] += $size;
                $this->publish($s, false);
                return [$calls, $size];
            });
            $this->reservedCalls = $calls;
            $this->reservedBytes = $size;
        }
        // Consume before encryption; neither failures nor process exit refund capacity.
        $this->reservedCalls--;
        $this->reservedBytes -= $n;
        return $this->provider->seal($purpose, $bytes);
    }

    /** Initialize exactly once for a fresh, never-used master key. Operator must enforce this precondition. */
    public static function initialize(
        Aes256Gcm $provider,
        string $path,
        int $calls = self::MAX_CALLS,
        int $bytes = self::MAX_BYTES
    ): self {
        if ($calls < 1 || $calls > self::MAX_CALLS || $bytes < 1 || $bytes > self::MAX_BYTES)
            throw new StorageError('Invalid budget limits');
        $dir = realpath(dirname($path));
        if ($dir === false || str_contains($path, '://') || is_link($path))
            throw new StorageError('Invalid budget path');
        $self = new self($provider, $path);
        $self->locked(function () use ($self, $calls, $bytes) {
            $self->publish(
                [
                    'format' => 1,
                    'domain' => $self->domain(),
                    'calls' => 0,
                    'bytes' => 0,
                    'limit_calls' => $calls,
                    'limit_bytes' => $bytes
                ],
                true
            );
        });
        return $self;
    }

    private function locked(callable $fn): mixed {
        $lock = $this->path . '.lock';
        if (is_link($lock)) throw new StorageError('Invalid budget lock');
        $mask = umask(0077);
        try {
            $f = @fopen($lock, 'c+b');
        } finally {
            umask($mask);
        }
        if ($f === false) throw new StorageError('Cannot open budget lock');
        try {
            $st = fstat($f);
            if (!$st || ($st['mode'] & 0170000) !== 0100000 || ($st['mode'] & 0077) !== 0 || !flock($f, LOCK_EX))
                throw new StorageError('Invalid budget lock');
            return $fn();
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }

    private function read(): array {
        clearstatcache(true, $this->path);
        if (
            is_link($this->path)
                || !is_file($this->path)
                || (fileperms($this->path) & 0077) !== 0
                || filesize($this->path) > 4096
        )
            throw new StorageError('Missing or invalid budget ledger');
        $raw = @file_get_contents($this->path);
        if ($raw === false) throw new StorageError('Cannot read budget');
        $doc = Codec::decode($raw);
        $s = $doc['state'] ?? null;
        if (
            !is_array($s)
                || !is_string($doc['mac'] ?? null)
                || !hash_equals($this->objectId("gcm-budget\0" . Codec::encode($s)), $doc['mac'])
                || ($s['format'] ?? null) !== 1
                || ($s['domain'] ?? null) !== $this->domain()
        )
            throw new StorageError('Budget authentication failed');
        foreach (['calls', 'bytes', 'limit_calls', 'limit_bytes'] as $k)
            if (!is_int($s[$k] ?? null) || $s[$k] < 0) throw new StorageError('Invalid budget counter');
        if ($s['limit_calls'] < 1
            || $s['limit_calls'] > self::MAX_CALLS
            || $s['limit_bytes'] < 1
            || $s['limit_bytes'] > self::MAX_BYTES
            || $s['calls'] > $s['limit_calls']
            || $s['bytes'] > $s['limit_bytes'])
            throw new StorageError('Invalid budget limits');
        return $s;
    }

    public function status(): array {
        return $this->locked(fn () => $this->read());
    }

    private function publish(array $s, bool $create): void {
        if (is_link($this->path) || ($create && file_exists($this->path)))
            throw new StorageError('Budget already exists or invalid path');
        $data = Codec::encode(['state' => $s, 'mac' => $this->objectId("gcm-budget\0" . Codec::encode($s))]);
        $dir = dirname($this->path);
        $tmp = $dir . '/.gcm-budget-' . bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $f = @fopen($tmp, 'xb');
        } finally {
            umask($mask);
        }
        if ($f === false) throw new StorageError('Cannot create budget temporary file');
        try {
            if (fwrite($f, $data) !== strlen($data) || !fflush($f) || !fsync($f))
                throw new StorageError('Cannot persist budget');
            fclose($f);
            $f = null;
            if ($create) {
                if (!@link($tmp, $this->path)) throw new StorageError('Cannot initialize budget');
                if (!@unlink($tmp)) throw new StorageError('Cannot remove temporary budget');
            } elseif (!@rename($tmp, $this->path)) throw new StorageError('Cannot publish budget');
            $d = @fopen($dir, 'r');
            if ($d === false) throw new StorageError('Cannot open budget directory');
            try {
                if (!fsync($d)) throw new StorageError('Cannot sync budget directory');
            } finally {
                fclose($d);
            }
        } finally {
            if (is_resource($f)) fclose($f);
            if (file_exists($tmp)) @unlink($tmp);
        }
    }
}

// Legacy PHP type names; native declarations above are authoritative.
