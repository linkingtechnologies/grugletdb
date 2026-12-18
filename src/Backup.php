<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Database.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Original archive implementation. Snapshot-copy protocol informed by BoltDB Tx.WriteTo/CopyFile.
// A repository's HEAD points to an archive catalog, never to a live database manifest.
final class BackupRepository {
    public function __construct(private LocalStore $archive) {}

    private function domain(Database $db): void {
        if ($db->objects instanceof S3Store)
            throw new StorageError('v8 archive remapping not supported');
        $domain = $db->objects instanceof ObjectIdentityStore ? $db->objects->identityDomain() : 'plain-sha256';
        if ($domain !== $this->archive->identityDomain()) throw new StorageError('Backup encryption domain mismatch');
        if (!$db->engine instanceof BinaryLsm || $db->objects !== $db->commits)
            throw new StorageError('Backup requires binary engine and coordinated store');
        if (!$db->objects instanceof MaintenanceStore && !$db->objects instanceof AppendOnlyStore)
            throw new StorageError('Source must support maintenance protection');
    }

    private function manifest(ObjectStore $store, string $id): array {
        $m = (new ManifestMetadata($store))->read($id, 'lsm-binary', true);
        if (!is_array($m['state']['runs'] ?? null)) throw new StorageError('Invalid binary manifest');
        if ($m['parent'] !== null) Codec::checkId($m['parent']);
        if (isset($m['time_us']) && (!is_int($m['time_us']) || $m['time_us'] <= 0))
            throw new StorageError('Invalid manifest time');
        return $m;
    }

    private function catalog(?string $head): array {
        if ($head === null) return ['format' => 'grugletdb-archive-v1', 'entries' => []];
        $c = Codec::decode($this->archive->get($head));
        if (($c['format'] ?? null) !== 'grugletdb-archive-v1'
            || !is_array($c['entries'] ?? null)
            || !array_is_list($c['entries'])
            || !$c['entries'])
            throw new StorageError('Not a backup repository');
        $seen = [];
        $last = null;
        $lastTime = null;
        foreach ($c['entries'] as $entry) {
            if (
                !is_array($entry)
                    || !is_string($entry['snapshot'] ?? null)
                    || !array_key_exists('time_us', $entry)
                    || !array_key_exists('parent', $entry)
            )
                throw new StorageError('Invalid backup entry');
            $id = $entry['snapshot'];
            Codec::checkId($id);
            if ($entry['parent'] !== null) Codec::checkId($entry['parent']);
            if (isset($seen[$id]) || ($last !== null && $entry['parent'] !== $last))
                throw new StorageError('Archive history discontinuity');
            $time = $entry['time_us'];
            if ($time !== null && (!is_int($time) || $time <= 0 || ($lastTime !== null && $time <= $lastTime)))
                throw new StorageError('Archive time order');
            if ($time === null && $lastTime !== null) throw new StorageError('Missing timestamp in timed history');
            $seen[$id] = true;
            $last = $id;
            $lastTime = $time;
        }
        return $c;
    }

    public function entries(): array {
        $lease = $this->archive->protect();
        try {
            return $this->catalog($this->archive->head())['entries'];
        } finally {
            $lease->release();
        }
    }

    /** Full starts a fresh archive at one consistent snapshot; incremental follows every parent since its last capture. */
    public function capture(Database $source, bool $incremental = false): array {
        return $source->objects instanceof FreshReadStore
            ? $source->objects->withFreshReads(fn () => $this->captureFresh($source, $incremental))
            : $this->captureFresh($source, $incremental);
    }

    private function captureFresh(Database $source, bool $incremental): array {
        $this->domain($source);
        $start = hrtime(true);
        $sourceLease = $source->protect();
        $destLease = null;
        try {
            $destLease = $this->archive->protect();
            $old = $this->archive->head();
            $catalog = $this->catalog($old);
            $entries = $catalog['entries'];
            if ($incremental !== ($old !== null))
                throw new StorageError($incremental ? 'Full backup required first' : 'Full requires empty archive');
            $base = $entries ? end($entries)['snapshot'] : null;
            $head = $source->commits->head() ?? throw new StorageError('Empty database');
            $cursor = $head;
            $new = [];
            $seen = [];
            while ($cursor !== $base) {
                if ($cursor === null || isset($seen[$cursor]))
                    throw new StorageError('Incremental history gap or divergent source');
                $seen[$cursor] = true;
                $m = $this->manifest($source->objects, $cursor);
                $new[] = ['snapshot' => $cursor, 'parent' => $m['parent'], 'time_us' => $m['time_us'] ?? null];
                if (!$incremental) break;
                $cursor = $m['parent'];
            }
            if (!$new)
                return [
                    'snapshot' => $head,
                    'new_snapshots' => 0,
                    'copied_objects' => 0,
                    'reused_objects' => 0,
                    'copied_payload_bytes' => 0,
                    'elapsed_ms' => (hrtime(true) - $start) / 1e6
                ];
            $copied = 0;
            $reused = 0;
            $bytes = 0;
            $visited = [];
            $copy = function (string $id) use ($source, &$visited, &$copied, &$reused, &$bytes): void {
                if (isset($visited[$id])) return;
                $visited[$id] = true;
                $data = $source->objects->get($id);
                if ($this->archive->hasVerifiedObject($id)) {
                    $reused++;
                    return;
                }
                if ($this->archive->put($data) !== $id) throw new StorageError('Backup identity mismatch');
                $copied++;
                $bytes += strlen($data);
            };
            foreach (array_reverse($new) as $entry) {
                $id = $entry['snapshot'];
                $m = $this->manifest($source->objects, $id);
                foreach ($source->engine->objects($m['state']) as $object) $copy($object);
                $copy($id);
                $entries[] = $entry;
            }
            $catalog['entries'] = $entries;
            $catalog['captured_us'] = $source->clock->nowMicros();
            $next = $this->archive->put(Codec::encode($catalog));
            $this->catalog($next); // validate ordering before publication
            if (!$this->archive->compareAndSwap($old, $next)) throw new Conflict('Archive catalog changed');
            return [
                'snapshot' => $head,
                'new_snapshots' => count($new),
                'copied_objects' => $copied,
                'reused_objects' => $reused,
                'copied_payload_bytes' => $bytes,
                'elapsed_ms' => (hrtime(true) - $start) / 1e6
            ];
        } finally {
            $destLease?->release();
            $sourceLease?->release();
        }
    }

    private function selected(array $entries, ?string $snapshot, ?int $timeUs): array {
        if (!$entries) throw new StorageError('Empty archive');
        if ($snapshot !== null && $timeUs !== null) throw new \InvalidArgumentException('Choose snapshot or time');
        if ($snapshot !== null) {
            foreach ($entries as $e) if ($e['snapshot'] === $snapshot) return $e;
            throw new StorageError('Snapshot not retained');
        }
        if ($timeUs === null) return end($entries);
        $last = end($entries)['time_us'];
        if ($last === null || $timeUs > $last) throw new StorageError('Time outside archived coverage');
        $best = null;
        foreach ($entries as $e) {
            if ($e['time_us'] === null) continue;
            if ($e['time_us'] > $timeUs) break;
            $best = $e;
        }
        return $best ?? throw new StorageError('Time outside archived coverage');
    }

    private function verifyEntries(array $entries): array {
        $engine = new BinaryLsm($this->archive);
        $ids = [];
        $bytes = 0;
        foreach ($entries as $e) {
            $id = $e['snapshot'];
            $m = $this->manifest($this->archive, $id);
            if ($m['parent'] !== $e['parent'] || ($m['time_us'] ?? null) !== $e['time_us'])
                throw new StorageError('Catalog manifest mismatch');
            foreach ($engine->objects($m['state']) as $block) {
                if (!isset($ids[$block])) {
                    $bytes += strlen($this->archive->get($block));
                    $ids[$block] = true;
                }
            }
            if (!isset($ids[$id])) {
                $bytes += strlen($this->archive->get($id));
                $ids[$id] = true;
            }
        }
        return ['snapshots' => count($entries), 'objects' => count($ids), 'payload_bytes' => $bytes];
    }

    public function verify(): array {
        $lease = $this->archive->protect();
        try {
            $entries = $this->catalog($this->archive->head())['entries'];
            if (!$entries) throw new StorageError('Empty archive');
            return $this->verifyEntries($entries);
        } finally {
            $lease->release();
        }
    }

    public function restore(LocalStore $destination, ?string $snapshot = null, ?int $timeUs = null): array {
        if ($destination->identityDomain() !== $this->archive->identityDomain())
            throw new StorageError('Restore encryption domain mismatch');
        $start = hrtime(true);
        $lease = $this->archive->protect();
        try {
            $entry = $this->selected($this->catalog($this->archive->head())['entries'], $snapshot, $timeUs);
            $verified = $this->verifyEntries([$entry]);
            $raw = Codec::decode($this->archive->get($entry['snapshot']));
            $db = openDatabase('lsm-o1', $this->archive, 0);
            $db->backup($destination, $destination, $entry['snapshot']);
            return $entry + $verified + ['elapsed_ms' => (hrtime(true) - $start) / 1e6];
        } finally {
            $lease->release();
        }
    }

    /** Keep a contiguous suffix. Garbage collection is a separate, conservative operation. */
    public function retain(int $count): int {
        if ($count < 1) throw new \InvalidArgumentException('Retention must keep at least one snapshot');
        $lease = $this->archive->protect();
        try {
            $old = $this->archive->head();
            $c = $this->catalog($old);
            if (!$c['entries']) throw new StorageError('Empty archive');
            $removed = max(0, count($c['entries']) - $count);
            if (!$removed) return 0;
            $c['entries'] = array_slice($c['entries'], -$count);
            $id = $this->archive->put(Codec::encode($c));
            if (!$this->archive->compareAndSwap($old, $id)) throw new Conflict('Archive catalog changed');
            return $removed;
        } finally {
            $lease->release();
        }
    }

    public function collect(): array {
        return $this->archive->collect(function (?string $head, array $ids): array {
            if ($head === null) throw new StorageError('Empty archive');
            $entries = $this->catalog($head)['entries'];
            $this->verifyEntries($entries);
            $live = [$head => true];
            $engine = new BinaryLsm($this->archive);
            foreach ($entries as $e) {
                $id = $e['snapshot'];
                $live[$id] = true;
                foreach ($engine->objects($this->manifest($this->archive, $id)['state']) as $block)
                    $live[$block] = true;
            }
            return $live;
        });
    }
}

// Legacy PHP type names; native declarations above are authoritative.
