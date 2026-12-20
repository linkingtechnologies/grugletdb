<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original experimental implementation. No upstream source copied.
interface ObjectStore {
    public function get(string $id): string;

    public function getRange(string $id, int $offset, int $length): string;

    public function put(string $bytes): string; // durable immutable content, backend-defined 256-bit id
}

// A range is trustworthy only after checking the digest from an already verified descriptor.
interface VerifiedRangeStore {
    public function supportsVerifiedRanges(): bool;

    public function verifiedRange(string $id, int $offset, int $length, string $digest, ?int $packSize = null): string;
}

// Backend promises no removal of published objects while readers or backups exist.
interface AppendOnlyStore {}

// Cache bypass for operations that certify the authoritative copy.
interface FreshReadStore {
    public function withFreshReads(callable $work): mixed;
}

interface ObjectIdentityStore {
    public function objectId(string $bytes): string;

    public function identityDomain(): string;
}

interface CommitStore {
    public function head(): ?string;

    public function compareAndSwap(?string $expected, string $next): bool;
}

interface CoordinatedCommitStore extends CommitStore {
    public function publish(callable $build): string;
}

// Optional capability: destructive maintenance is only available on a backend
// that can exclude all cooperating readers, writers and backups.
interface KeyLockStore {
    public function withKeyLock(string $key, callable $work): mixed;
}

interface MaintenanceStore {
    public function protect(): Lease;

    public function collect(callable $mark): array;

    public function tryCompaction(callable $work): bool;
}

interface Lease {
    public function release(): void;
}

final class LocalLease implements Lease {
    public function __construct(private $handle) {}

    private function __clone() {}

    public function __serialize(): array {
        throw new \LogicException('Lease cannot be serialized');
    }

    public function release(): void {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    // Safety net only: every internal path releases explicitly in try/finally.
    public function __destruct() {
        $this->release();
    }
}

final class LeaseGroup implements Lease {
    public function __construct(private array $leases) {}

    private function __clone() {}

    public function __serialize(): array {
        throw new \LogicException('Lease cannot be serialized');
    }

    public function release(): void {
        while ($this->leases) {
            array_pop($this->leases)->release();
        }
    }

    public function __destruct() {
        $this->release();
    }
}

class StorageError extends \RuntimeException {}

// An explicitly nonblocking maintenance open/head could not acquire the commit lock, or Windows kept refusing a
// file that another program holds open. In both cases nothing was published.
class StorageBusy extends StorageError {}

class UnknownCommit extends StorageError {
    public ?string $transactionId = null;
}

class Conflict extends \RuntimeException {}

final class Codec {
    public static function encode(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(string $bytes): array {
        try {
            $v = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new StorageError('Invalid JSON object', 0, $e);
        }
        if (!is_array($v)) throw new StorageError('Expected JSON array or object');
        return $v;
    }

    public static function id(string $bytes): string {
        return hash('sha256', $bytes);
    }

    public static function checkId(string $id): void {
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $id)) throw new StorageError('Invalid object id');
    }

    public static function checked(string $id, string $bytes): string {
        if (!hash_equals($id, self::id($bytes))) throw new StorageError('Object checksum mismatch: ' . $id);
        return $bytes;
    }
}

final class MemoryStore implements ObjectStore, CommitStore {
    private array $objects = [];
    private ?string $current = null;
    public function get(string $id): string {
        return Codec::checked($id, $this->objects[$id] ?? throw new StorageError('Missing object'));
    }
    public function getRange(string $id, int $offset, int $length): string {
        if ($offset < 0 || $length < 0) throw new StorageError('Invalid range');
        return substr($this->get($id), $offset, $length);
    }
    public function put(string $bytes): string {
        $id = Codec::id($bytes);
        $this->objects[$id] = $bytes;
        return $id;
    }
    public function head(): ?string {
        return $this->current;
    }
    public function compareAndSwap(?string $expected, string $next): bool {
        if ($this->current !== $expected) return false;
        $this->get($next);
        $this->current = $next;
        return true;
    }
}

require_once __DIR__ . '/Encryption.php';
require_once __DIR__ . '/GroupCommit.php';
require_once __DIR__ . '/Checkpoints.php';

final class LocalStore implements ObjectStore, ObjectIdentityStore, CoordinatedCommitStore, MaintenanceStore, GroupCommitStore, KeyLockStore {
    use LocalGroupCommit;
    private const MAX_OBJECT_BYTES = 67108832; // same logical object ceiling as S3
    private bool $deferObjectDirSync = false;
    private bool $objectDirDirty = false;
    public array $syncMetrics = ['file_syncs' => 0, 'directory_syncs' => 0];
    // Process-local cumulative I/O counters, not physical device write counts.
    public array $ioMetrics = ['temp_bytes_written' => 0, 'object_bytes_published' => 0,
        'objects_published' => 0, 'object_reuses' => 0, 'file_sync_ns' => 0, 'directory_sync_ns' => 0];
    public function __construct(
        private string $dir,
        private bool $durable = true,
        private ?\Closure $failpoint = null,
        private ?EncryptionProvider $encryption = null,
        private bool $nonBlockingOpen = false,
        private bool $fastLocalGroup = true,
        private int $compactionByteBudget = 8388608,
        private bool $adaptiveLocalGroup = true,
        private bool $inspectionOnly = false
    ) {
        if ($compactionByteBudget < 0) throw new \InvalidArgumentException('compactionByteBudget');
        self::assertLocalType(rtrim($dir, '/') ?: '/', true);
        if ($this->inspectionOnly) {
            self::assertLocalType($dir . '/objects', true);
            if (!is_dir($dir) || !is_dir($dir . '/objects')) throw new StorageError('Existing store required');
            $this->checkEncryptionMode();
            return;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new StorageError('mkdir database');
        self::assertLocalType($dir . '/objects', true);
        if (!is_dir($dir . '/objects') && !@mkdir($dir . '/objects', 0700) && !is_dir($dir . '/objects'))
            throw new StorageError('mkdir objects');
        $this->syncInitialDirectories();
        $this->checkEncryptionMode();
    }
    public function directory(): string { return $this->dir; }
    /** Existing local store only; never creates or repairs files. Existing locks required. */
    public static function forInspection(string $dir, ?EncryptionProvider $encryption = null): self {
        return new self($dir, encryption: $encryption, nonBlockingOpen: true, inspectionOnly: true);
    }
    private function requireWritable(): void {
        if ($this->inspectionOnly) throw new StorageError('Inspection store is read only');
    }
    public function hasInitializationMarker(): bool {
        $p = $this->dir . '/INITIALIZED';
        self::assertLocalType($p);
        return is_file($p);
    }
    public function tryProtect(): ?Lease {
        return $this->maintenanceLock('maintenance.lock', LOCK_SH | LOCK_NB);
    }
    /** Approximate bounded inventory; never reads payloads or reports file names. */
    public function operationalInventory(int $limit = 100000): array {
        if ($limit < 1 || $limit > 1000000) throw new \InvalidArgumentException('Inventory limit');
        $out = [
            'object_files' => 0,
            'object_bytes' => 0,
            'queue_requests' => 0,
            'queue_results' => 0,
            'entries_examined' => 0,
            'complete' => true
        ];
        foreach (['objects', 'group'] as $name) {
            $dir = $this->dir . '/' . $name;
            self::assertLocalType($dir, true);
            if (!is_dir($dir)) {
                if ($name === 'objects') throw new StorageError('Missing objects');
                continue;
            }
            foreach (new \FilesystemIterator($dir) as $entry) {
                if ($out['entries_examined'] >= $limit) {
                    $out['complete'] = false;
                    break 2;
                }
                $out['entries_examined']++;
                $n = $entry->getFilename();
                $st = @lstat($entry->getPathname());
                if ($st === false) continue;
                if (($st['mode'] & 0170000) !== 0100000) continue;
                if ($name === 'objects' && preg_match('/\A[0-9a-f]{64}\z/D', $n)) {
                    $out['object_files']++;
                    $out['object_bytes'] += $st['size'];
                } elseif ($name === 'group' && preg_match('/\Arequest-[0-9a-f]{32}\z/D', $n)) $out['queue_requests']++;
                elseif ($name === 'group' && preg_match('/\Aresult-[0-9a-f]{32}\z/D', $n)) $out['queue_results']++;
            }
        }
        $free = @disk_free_space($this->dir);
        $total = @disk_total_space($this->dir);
        $out['filesystem_free_bytes'] = $free === false ? null : (int) $free;
        $out['filesystem_total_bytes'] = $total === false ? null : (int) $total;
        return $out;
    }
    public function compactionByteBudget(): int {
        return $this->compactionByteBudget;
    }
    /** Stored file bytes, including encryption envelope; planning hint only.
     * Caller must hold a maintenance lease. No payload reads or integrity claims. */
    public function storedRunBytes(array $runs): array {
        $sizes = [];
        $result = [];
        self::assertLocalType($this->dir . '/objects', true);
        foreach ($runs as $run) {
            $seen = [];
            $total = 0;
            foreach ($run['blocks'] as $b) {
                $id = $b['id'];
                Codec::checkId($id);
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                if (!isset($sizes[$id])) {
                    $p = $this->dir . '/objects/' . $id;
                    self::assertLocalType($p);
                    $n = @filesize($p);
                    if ($n === false || $n < 1 || $n > self::MAX_OBJECT_BYTES + ($this->encryption === null ? 0 : 32))
                        throw new StorageError('Invalid compaction object size');
                    $sizes[$id] = $n;
                }
                $total += $sizes[$id];
            }
            $result[] = $total;
        }
        return $result;
    }
    // Defense in depth for trusted directories. This is not a race-free
    // openat/O_NOFOLLOW sandbox against a concurrently hostile OS writer.
    private static function assertLocalType(string $path, bool $directory = false): void {
        if (str_contains($path, '://') || str_contains($path, "\0")) throw new StorageError('Invalid local path');
        clearstatcache(true, $path);
        $st = @lstat($path);
        if ($st === false) return;
        if (($st['mode'] & 0170000) !== ($directory ? 0040000 : 0100000))
            throw new StorageError('Unexpected local file type');
    }
    // A recursive mkdir can create several ancestor links. On first open (or
    // retry before STORAGE_MODE publication), sync the canonical ancestry
    // bottom-up on the same filesystem. Existing mountpoints are provisioned
    // by the operator. A readable, fsync-capable ancestry is required here.
    private function syncInitialDirectories(): void {
        if (!$this->durable) return;
        $real = realpath($this->dir);
        if ($real === false) throw new StorageError('Resolve database directory');
        $this->syncDir($real);
        $parent = dirname($real);
        clearstatcache(true, $this->dir . '/STORAGE_MODE');
        if (is_file($this->dir . '/STORAGE_MODE')) {
            $this->syncDir($parent);
            return;
        }
        $st = @stat($real);
        if ($st === false) throw new StorageError('Stat database directory');
        while ($parent !== $real) {
            $ps = @stat($parent);
            if ($ps === false) throw new StorageError('Stat database ancestor: ' . $parent);
            if ($ps['dev'] !== $st['dev']) break;
            $this->syncDir($parent);
            $real = $parent;
            $parent = dirname($real);
        }
    }
    public function identityDomain(): string {
        return $this->encryption?->domain() ?? 'plain-sha256';
    }
    public function objectId(string $bytes): string {
        return $this->encryption?->objectId($bytes) ?? Codec::id($bytes);
    }
    private function seal(string $purpose, string $bytes): string {
        return $this->encryption?->seal($purpose, $bytes) ?? $bytes;
    }
    private function unseal(string $purpose, string $bytes): string {
        return $this->encryption?->open($purpose, $bytes) ?? $bytes;
    }
    private function checkEncryptionMode(): void {
        // Established stores need no exclusive lock merely to validate identity.
        // Keep the initialization durability barriers in the constructor.
        // Missing mode/marker must be repaired only under the original EX path.
        if (!$this->inspectionOnly && $this->hasInitializationMarker()) {
            $f = $this->lock(LOCK_SH | ($this->nonBlockingOpen ? LOCK_NB : 0));
            try {
                $path = $this->dir . '/STORAGE_MODE';
                self::assertLocalType($path);
                clearstatcache(true, $path);
                if (is_file($path) && $this->hasInitializationMarker()) {
                    $expected = "GrugletDB-storage-v1\n" . $this->identityDomain() . "\n";
                    $actual = @file_get_contents($path, false, null, 0, 257);
                    if ($actual === false || !hash_equals($expected, $actual))
                        throw new StorageError('Storage encryption mode or key mismatch');
                    $this->readHead();
                    return;
                }
            } finally {
                flock($f, LOCK_UN);
                fclose($f);
            }
        }
        // All local opens agree on a mode, even for an empty database.
        $f = $this->lock(($this->inspectionOnly ? LOCK_SH : LOCK_EX) | ($this->nonBlockingOpen ? LOCK_NB : 0));
        try {
            $path = $this->dir . '/STORAGE_MODE';
            self::assertLocalType($path);
            $expected = "GrugletDB-storage-v1\n" . $this->identityDomain() . "\n";
            clearstatcache(true, $path);
            if (file_exists($path)) {
                $actual = @file_get_contents($path, false, null, 0, 257);
                if ($actual === false || !hash_equals($expected, $actual))
                    throw new StorageError('Storage encryption mode or key mismatch');
                // A missing marker cannot turn an encrypted HEAD into a plaintext HEAD.
                if (!$this->inspectionOnly && $this->readHead() !== null) $this->markInitialized();
                return;
            }
            if ($this->inspectionOnly) throw new StorageError('Existing storage mode required');
            // Legacy plaintext stores are supported, but no in-place encryption or implicit migration.
            if ($this->encryption !== null) {
                if (
                    file_exists($this->dir . '/HEAD')
                        || (new \FilesystemIterator($this->dir . '/objects'))->valid()
                        || is_dir($this->dir . '/group')
                )
                    throw new StorageError('Encryption requires a new empty database directory');
            } elseif ($this->readHead() !== null) $this->markInitialized();
            $tmp = $this->writeTemp($this->dir, $expected);
            if (!self::replace($tmp, $path)) throw self::abandon($tmp, new StorageError('Publish storage mode'));
            $this->syncDir($this->dir);
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }
    private function maintenanceLock(string $name, int $mode): ?Lease {
        if (($mode & LOCK_EX) !== 0) $this->requireWritable();
        self::assertLocalType($this->dir . '/' . $name);
        $f = @fopen($this->dir . '/' . $name, $this->inspectionOnly ? 'rb' : 'c+b');
        if ($f === false) throw new StorageError('Open maintenance lock');
        $blocked = 0;
        if (!flock($f, $mode, $blocked)) {
            fclose($f);
            if ($blocked) return null;
            throw new StorageError('Acquire maintenance lock');
        }
        return new LocalLease($f);
    }
    private static array $keyLocksHeld = [];
    public array $keyLockMetrics = ['sets' => 0, 'stripes' => 0, 'wait_ns' => 0];
    public function withKeyLock(string $key, callable $work): mixed {
        return $this->withKeyLocks([$key], $work);
    }
    /** Cooperative advisory locks. Acquire before opening a transaction.
     * Same logical keys/domain across callers; no nested lock sets. OCC remains
     * authoritative even when another caller does not participate. */
    public function withKeyLocks(array $keys, callable $work): mixed {
        if (!array_is_list($keys) || count($keys) < 1 || count($keys) > 256)
            throw new \InvalidArgumentException('Expected 1..256 lock keys');
        $pid = getmypid();
        if (isset(self::$keyLocksHeld[$pid])) throw new \LogicException('Nested key locks');
        $stripes = [];
        foreach ($keys as $key) {
            if (!is_string($key) || strlen($key) > 1048576) throw new \InvalidArgumentException('Invalid lock key');
            $stripes['key-' . substr($this->objectId("key-lock\0" . $key), 0, 2) . '.lock'] = true;
        }
        $names = array_keys($stripes);
        sort($names, SORT_STRING);
        $held = [];
        self::$keyLocksHeld[$pid] = true;
        $start = hrtime(true);
        try {
            foreach ($names as $name)
                $held[] = $this->maintenanceLock($name, LOCK_EX) ?? throw new StorageError('Acquire key lock');
            $this->keyLockMetrics['sets']++;
            $this->keyLockMetrics['stripes'] += count($names);
            $this->keyLockMetrics['wait_ns'] += hrtime(true) - $start;
            return $work();
        } finally {
            foreach (array_reverse($held) as $lease) $lease->release();
            unset(self::$keyLocksHeld[$pid]);
        }
    }
    public function protect(): Lease {
        return $this->maintenanceLock('maintenance.lock', LOCK_SH | ($this->inspectionOnly ? LOCK_NB : 0))
            ?? throw new StorageBusy('Acquire shared maintenance lock');
    }
    /** Stage immutable compaction output under the caller's maintenance lease.
     * The callback must not publish HEAD or enter another batch. Every file
     * is synced immediately; object names are synced before returning.
     */
    public function stageCompactionObjects(callable $build): array {
        $this->requireWritable();
        if ($this->deferObjectDirSync) throw new \LogicException('Nested object batch');
        $this->deferObjectDirSync = true;
        $this->objectDirDirty = false;
        try {
            $result = $build();
            $this->finishObjectBatch();
            return $result;
        } finally {
            $this->deferObjectDirSync = false;
            $this->objectDirDirty = false;
        }
    }

    public function tryCompaction(callable $work): bool {
        $lease = $this->maintenanceLock('compaction.lock', LOCK_EX | LOCK_NB);
        if ($lease === null) return false;
        try {
            return $work();
        } finally {
            $lease->release();
        }
    }
    public function collect(callable $mark): array {
        $lease = $this->maintenanceLock('maintenance.lock', LOCK_EX | LOCK_NB);
        if ($lease === null) return ['busy' => true, 'deleted' => 0, 'bytes' => 0];
        try {
            $dir = $this->dir . '/objects';
            self::assertLocalType($dir, true);
            $ids = [];
            foreach (new \FilesystemIterator($dir) as $entry) {
                $id = $entry->getFilename();
                if (preg_match('/\A[0-9a-f]{64}\z/D', $id) && $entry->isFile() && !$entry->isLink()) $ids[$id] = true;
            }
            // Validate every retained root before any deletion. No deletion on a mark failure.
            // HEAD/CHECKPOINTS may have been renamed by a failed publisher.
            // Make the observed root namespace durable BEFORE unlinking any
            // objects. Otherwise a power loss could resurrect an older root
            // after its objects have already been removed.
            $live = $mark($this->durableHead(), $ids);
            $deleted = 0;
            $bytes = 0;
            foreach ($ids as $id => $_) {
                if (isset($live[$id])) continue;
                $path = $dir . '/' . $id;
                $size = filesize($path);
                if (!self::patiently(static fn (): bool => @unlink($path))) {
                    if (PHP_OS_FAMILY === 'Windows') continue;
                    throw new StorageError('GC unlink: ' . $id);
                }
                $deleted++;
                $bytes += $size === false ? 0 : $size;
            }
            $temps = 0;
            foreach ([$dir, $this->dir] as $base) {
                foreach (new \FilesystemIterator($base) as $entry) {
                    if (
                        preg_match('/\A\.tmp-[0-9a-f]{32}\z/D', $entry->getFilename())
                            && $entry->isFile()
                            && !$entry->isLink()
                    ) {
                        if (!self::patiently(static fn (): bool => @unlink($entry->getPathname()))) {
                            if (PHP_OS_FAMILY === 'Windows') continue;
                            throw new StorageError('GC temp unlink');
                        }
                        $temps++;
                    }
                }
                $this->syncDir($base);
            }
            if (is_dir($this->dir . '/group')) {
                foreach (new \FilesystemIterator($this->dir . '/group') as $entry) {
                    if (
                        preg_match(
                            '/\A(?:request-|result-|\.request-|\.result-)[0-9a-f]{32}\z/D',
                            $entry->getFilename()
                        )
                            && $entry->isFile()
                            && !$entry->isLink()
                    ) {
                        if (!@unlink($entry->getPathname())) throw new StorageError('GC queue unlink');
                        $temps++;
                    }
                }
            }
            return [
                'busy' => false,
                'deleted' => $deleted,
                'bytes' => $bytes,
                'retained' => count($live),
                'temps' => $temps
            ];
        } finally {
            $lease->release();
        }
    }
    // Advisory automatic-GC bookkeeping. A lost or stale value only changes when
    // the next collection runs, never what it is allowed to delete.
    public function collectionDue(int $interval): bool {
        $pending = $this->dir . '/GC_PENDING';
        self::assertLocalType($pending);
        if (@file_put_contents($pending, '.', FILE_APPEND) !== 1) return false;
        clearstatcache(true, $pending);
        $commits = (int) @filesize($pending);
        if ($commits < $interval) return false;
        // A collection costs O(live objects): space them out as the database grows.
        self::assertLocalType($this->dir . '/GC_LIVE');
        $live = (int) @file_get_contents($this->dir . '/GC_LIVE', false, null, 0, 20);
        return $commits >= intdiv($live, 8);
    }

    public function collectionDone(int $retained): void {
        @unlink($this->dir . '/GC_PENDING');
        @file_put_contents($this->dir . '/GC_LIVE', (string) $retained);
    }

    // Persistent pins, serialized with HEAD publication and excluded from GC by a shared lease.
    public function checkpoints(): array {
        $path = $this->dir . '/CHECKPOINTS';
        self::assertLocalType($path);
        clearstatcache(true, $path);
        if (!file_exists($path)) return [];
        $raw = @file_get_contents($path);
        if ($raw === false) throw new StorageError('Read checkpoints');
        $data = Codec::decode($this->unseal('checkpoints', $raw));
        if (($data['format'] ?? null) !== 1 || !is_array($data['pins'] ?? null))
            throw new StorageError('Checkpoint catalog format');
        foreach ($data['pins'] as $name => $pin) {
            if (
                !is_string($name)
                    || !preg_match('/\Acp:[A-Za-z0-9_-]{1,64}\z/D', $name)
                    || !is_array($pin)
                    || !is_string($pin['manifest_id'] ?? null)
            )
                throw new StorageError('Invalid checkpoint');
            Codec::checkId($pin['manifest_id']);
        }
        return $data['pins'];
    }
    private function changeCheckpoint(string $name, bool $create, ?string $sourceName = null): ?string {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $name)) throw new \InvalidArgumentException('Checkpoint name');
        $key = 'cp:' . $name;
        $lease = $this->protect();
        $f = null;
        try {
            $f = $this->lock(LOCK_EX);
            $pins = $this->checkpoints();
            if ($create) {
                if (isset($pins[$key])) throw new Conflict('Checkpoint already exists');
                $pin = CheckpointRoots::newCheckpoint($this->readHead(), $pins, $sourceName);
                $id = $pin['manifest_id'];
                $this->get($id);
                $pins[$key] = $pin;
            } else {
                if (!isset($pins[$key])) throw new StorageError('Unknown checkpoint');
                $id = $pins[$key]['manifest_id'];
                unset($pins[$key]);
            }
            $tmp = $this->writeTemp(
                $this->dir,
                $this->seal('checkpoints', Codec::encode(['format' => 1, 'pins' => $pins]))
            );
            if (!self::replace($tmp, $this->dir . '/CHECKPOINTS'))
                throw self::abandon($tmp, new UnknownCommit('Checkpoint catalog publication uncertain'));
            try {
                $this->syncDir($this->dir);
            } catch (\Throwable $e) {
                throw new UnknownCommit('Checkpoint catalog published, durability unknown', 0, $e);
            }
            return $id;
        } finally {
            if (is_resource($f)) {
                flock($f, LOCK_UN);
                fclose($f);
            }
            $lease->release();
        }
    }
    public function createCheckpoint(string $name, ?string $sourceName = null): string {
        return $this->changeCheckpoint($name, true, $sourceName);
    }
    public function deleteCheckpoint(string $name): void {
        $this->changeCheckpoint($name, false);
    }
    // Reuse already durable objects in an incremental archive; verify before trusting them.
    public function hasVerifiedObject(string $id): bool {
        Codec::checkId($id);
        $path = $this->dir . '/objects/' . $id;
        clearstatcache(true, $path);
        if (!is_file($path)) return false;
        $this->get($id);
        return true;
    }
    private function syncDir(string $dir): void {
        // Windows cannot open a directory to fsync it. File contents are still
        // synced, but a rename may not survive power loss: development use only.
        if (!$this->durable || PHP_OS_FAMILY === 'Windows') return;
        $f = @fopen($dir, 'r');
        if ($f === false) throw new StorageError('Open directory for fsync: ' . $dir);
        try {
            $started = hrtime(true);
            if (!fsync($f)) throw new StorageError('Directory fsync: ' . $dir);
            $this->ioMetrics['directory_sync_ns'] += hrtime(true) - $started;
            $this->syncMetrics['directory_syncs']++;
        } finally {
            fclose($f);
        }
    }
    private function writeTemp(string $dir, string $bytes): string {
        $path = $dir . '/.tmp-' . bin2hex(random_bytes(16));
        $f = @fopen($path, 'xb');
        if ($f === false) throw new StorageError('Create temp');
        try {
            for ($p = 0, $n = strlen($bytes); $p < $n;) {
                $w = fwrite($f, substr($bytes, $p));
                if ($w === false || $w === 0) throw new StorageError('Short write');
                $p += $w;
                $this->ioMetrics['temp_bytes_written'] += $w;
            }
            if (!fflush($f)) throw new StorageError('File sync');
            if ($this->durable) {
                $started = hrtime(true);
                if (!fsync($f)) throw new StorageError('File sync');
                $this->ioMetrics['file_sync_ns'] += hrtime(true) - $started;
                $this->syncMetrics['file_syncs']++;
            }
        } catch (\Throwable $e) {
            fclose($f);
            @unlink($path);
            throw $e;
        }
        if (!fclose($f)) {
            @unlink($path);
            throw new StorageError('Close temp');
        }
        return $path;
    }
    public function get(string $id): string {
        Codec::checkId($id);
        self::assertLocalType($this->dir . '/objects', true);
        self::assertLocalType($this->dir . '/objects/' . $id);
        $size = @filesize($this->dir . '/objects/' . $id);
        if ($size !== false && $size > self::MAX_OBJECT_BYTES + ($this->encryption === null ? 0 : 32))
            throw new StorageError('Local object size limit');
        $read = fn () => @file_get_contents($this->dir . '/objects/' . $id, false, null, 0, self::MAX_OBJECT_BYTES + 33);
        $b = $read();
        // A missing object is an error at once; an existing one that cannot be read may only be held for a moment.
        if ($b === false && is_file($this->dir . '/objects/' . $id)) $b = self::patiently($read);
        if ($b === false) {
            if (is_file($this->dir . '/objects/' . $id)) throw self::unreadable('Read object: ' . $id);
            throw new StorageError('Missing object: ' . $id);
        }
        if (strlen($b) > self::MAX_OBJECT_BYTES + ($this->encryption === null ? 0 : 32))
            throw new StorageError('Local object size limit');
        $b = $this->unseal('object:' . $id, $b);
        if (strlen($b) > self::MAX_OBJECT_BYTES) throw new StorageError('Local object size limit');
        if (!hash_equals($id, $this->objectId($b))) throw new StorageError('Object identity mismatch');
        return $b;
    }
    public function getRange(string $id, int $offset, int $length): string {
        if ($offset < 0 || $length < 0) throw new StorageError('Invalid range');
        return substr($this->get($id), $offset, $length);
    }
    // A group holds the commit lock while staging immutable objects. File fsync
    // is never deferred: only the directory barrier is coalesced.
    private function objectDirectoryBarrier(): void {
        if ($this->deferObjectDirSync) {
            $this->objectDirDirty = true;
            return;
        }
        $this->syncDir($this->dir . '/objects');
    }
    private function finishObjectBatch(): void {
        if ($this->objectDirDirty) {
            if ($this->failpoint)($this->failpoint)('before_object_batch_sync');
            $this->syncDir($this->dir . '/objects');
            if ($this->failpoint)($this->failpoint)('after_object_batch_sync');
        }
        $this->objectDirDirty = false;
        $this->deferObjectDirSync = false;
    }
    public function put(string $bytes): string {
        $this->requireWritable();
        if (strlen($bytes) > self::MAX_OBJECT_BYTES) throw new StorageError('Local object size limit');
        $id = $this->objectId($bytes);
        $dir = $this->dir . '/objects';
        $path = $dir . '/' . $id;
        self::assertLocalType($dir, true);
        self::assertLocalType($path);
        // Same hash means identical bytes; replacement is atomic and never changes contents.
        clearstatcache(true, $path);
        if (is_file($path)) {
            $this->get($id);
            $this->ioMetrics['object_reuses']++;
            $this->objectDirectoryBarrier();
            return $id;
        }
        $sealed = $this->seal('object:' . $id, $bytes);
        if (strlen($sealed) > self::MAX_OBJECT_BYTES + 32) throw new StorageError('Local physical object size limit');
        $tmp = $this->writeTemp($dir, $sealed);
        if (!self::replace($tmp, $path)) throw self::abandon($tmp, new StorageError('Publish immutable object'));
        $this->ioMetrics['object_bytes_published'] += strlen($sealed);
        $this->ioMetrics['objects_published']++;
        $this->objectDirectoryBarrier();
        return $id;
    }
    // Windows refuses to replace, delete or read a file that another program holds open without allowing it
    // (antivirus, backup, indexer, synchronisation). Such holds are usually brief: try again for about two seconds.
    // Elsewhere an open file blocks nothing, and a failure is reported at once.
    private static function patiently(callable $attempt): mixed {
        $result = $attempt();
        if (PHP_OS_FAMILY !== 'Windows') return $result;
        for ($pause = 1000; $result === false && $pause <= 1024000; $pause *= 2) {
            usleep($pause);
            $result = $attempt();
        }
        return $result;
    }

    // A file that exists and cannot be read. On Windows another program may hold it without allowing readers.
    private static function unreadable(string $what): StorageError {
        return PHP_OS_FAMILY === 'Windows' ? new StorageBusy($what . ': Windows refused the file') : new StorageError($what);
    }

    private static function replace(string $tmp, string $path): bool {
        return self::patiently(static fn (): bool => @rename($tmp, $path));
    }

    // A temporary file that could not take its final name. On Windows, finding it still there proves that the rename
    // did not happen; where that cannot be shown, the caller's own error stands.
    private static function abandon(string $tmp, \Throwable $otherwise): \Throwable {
        clearstatcache(true, $tmp);
        $unchanged = PHP_OS_FAMILY === 'Windows' && is_file($tmp);
        @unlink($tmp);
        return $unchanged
            ? new StorageBusy($otherwise->getMessage() . ': not done, Windows refused the file')
            : $otherwise;
    }

    private function lock(int $mode) {
        if (($mode & LOCK_EX) !== 0) $this->requireWritable();
        self::assertLocalType($this->dir . '/commit.lock');
        $f = @fopen($this->dir . '/commit.lock', $this->inspectionOnly ? 'rb' : 'c+b');
        if ($f === false) throw new StorageError('Open commit lock');
        if (!flock($f, $mode, $blocked)) {
            fclose($f);
            if (($mode & LOCK_NB) && $blocked) throw new StorageBusy('Commit lock busy');
            throw new StorageError('Acquire commit lock');
        }
        return $f;
    }
    private function readHead(): ?string {
        self::assertLocalType($this->dir . '/HEAD');
        self::assertLocalType($this->dir . '/INITIALIZED');
        clearstatcache(true, $this->dir . '/HEAD');
        if (!file_exists($this->dir . '/HEAD')) {
            clearstatcache(true, $this->dir . '/INITIALIZED');
            if (file_exists($this->dir . '/INITIALIZED')) throw new StorageError('Initialized database HEAD missing');
            return null;
        }
        $b = self::patiently(fn () => @file_get_contents($this->dir . '/HEAD', false, null, 0, 257));
        if ($b !== false && strlen($b) > 256) throw new StorageError('HEAD size limit');
        if ($b === false) throw self::unreadable('Read HEAD');
        $id = trim($this->unseal('head', $b));
        Codec::checkId($id);
        return $id;
    }
    public function head(): ?string {
        $f = $this->lock(LOCK_SH | ($this->nonBlockingOpen ? LOCK_NB : 0));
        try {
            return $this->readHead();
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }
    // Explicit recovery barrier for reconciliation and destructive maintenance.
    // Ordinary snapshot reads do not force a directory fsync. Call under a
    // maintenance lease when the returned HEAD must remain reachable.
    public function durableHead(): ?string {
        $f = $this->lock(LOCK_EX | ($this->nonBlockingOpen ? LOCK_NB : 0));
        try {
            $head = $this->readHead();
            $this->syncDir($this->dir);
            if ($head !== null) $this->markInitialized();
            return $head;
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }
    // Called with exclusive commit lock only, after durable HEAD publication.
    // Existing stores are marked on open; an interrupted first commit may be
    // marked on recovery. This is a deletion guard, not anti-rollback security.
    private function markInitialized(): void {
        $path = $this->dir . '/INITIALIZED';
        self::assertLocalType($path);
        clearstatcache(true, $path);
        if (is_file($path)) return;
        $tmp = $this->writeTemp($this->dir, "GrugletDB-initialized-v1\n");
        if (!self::replace($tmp, $path))
            throw self::abandon($tmp, new StorageError('Publish initialization marker'));
        $this->syncDir($this->dir);
    }
    private function publishLocked(string $next): void {
        $this->get($next);
        $tmp = $this->writeTemp($this->dir, $this->seal('head', $next . "\n"));
        if ($this->failpoint)($this->failpoint)('before_head_rename');
        // A network filesystem may apply rename before reporting failure.
        if (!self::replace($tmp, $this->dir . '/HEAD'))
            throw self::abandon($tmp, new UnknownCommit('HEAD publication uncertain'));
        try {
            if ($this->failpoint)($this->failpoint)('after_head_rename');
            $this->syncDir($this->dir);
            $this->markInitialized();
        } catch (\Throwable $e) {
            throw new UnknownCommit('HEAD published, durability unknown', 0, $e);
        }
    }
    public function compareAndSwap(?string $expected, string $next): bool {
        if ($this->deferObjectDirSync) throw new \LogicException('Publication inside object batch');
        $f = $this->lock(LOCK_EX);
        try {
            if ($this->readHead() !== $expected) return false;
            $this->publishLocked($next);
            return true;
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }
    public function publish(callable $build): string {
        if ($this->deferObjectDirSync) throw new \LogicException('Publication inside object batch');
        $f = $this->lock(LOCK_EX);
        try {
            // Coalesce only directory barriers for immutable objects staged
            // under this lock. Every individual file is still synced by put().
            $this->deferObjectDirSync = true;
            $this->objectDirDirty = false;
            $next = $build($this->readHead());
            $this->finishObjectBatch();
            $this->publishLocked($next);
            return $next;
        } finally {
            // Failed builds leave unreachable immutable objects, never a new
            // HEAD. Future reuse must establish its own directory barrier.
            $this->deferObjectDirSync = false;
            $this->objectDirDirty = false;
            flock($f, LOCK_UN);
            fclose($f);
        }
    }
}

// Holds intermediate nodes in memory, publishing only reachable final nodes.
final class Stage {
    private array $pending = [];

    public function __construct(private ObjectStore $store) {}

    public function get(string $id): array {
        return Codec::decode($this->pending[$id] ?? $this->store->get($id));
    }

    public function add(array $node): string {
        $b = Codec::encode($node);
        $id = $this->store instanceof ObjectIdentityStore ? $this->store->objectId($b) : Codec::id($b);
        $this->pending[$id] = $b;
        return $id;
    }

    public function flushTree(string $id): void {
        if (!isset($this->pending[$id])) return;
        $b = $this->pending[$id];
        $n = Codec::decode($b);
        if (isset($n['children'])) foreach ($n['children'] as $c) $this->flushTree($c['id']);
        $this->store->put($b);
        unset($this->pending[$id]);
    }
}

// Legacy PHP type names; native declarations above are authoritative.
