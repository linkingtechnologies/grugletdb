<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Local cooperative group commit; transport is an optional backend capability.
interface GroupCommitStore extends CommitStore {
    /** $plan(currentHead, requests) => [nextHead|null, outcomes keyed by transaction id]. */
    public function groupPublish(array $request, callable $plan): string;
}

// Original queue-pressure controller. No extra waiting for lone or saturated
// queues; the existing request/byte limits remain authoritative at collection.
final class LocalBatchPolicy {
    public static function windowUs(int $pending, int $bytes): int {
        if ($pending < 0 || $bytes < 0) throw new \InvalidArgumentException('Queue pressure');
        if ($pending < 2 || $pending >= 16 || $bytes >= 2097152) return 0;
        if ($pending >= 8 || $bytes >= 1048576) return 250;
        return 1000;
    }
}

trait LocalGroupCommit {
    public array $groupMetrics = [
        'groups_published' => 0,
        'transactions_published' => 0,
        'groups_resolved' => 0,
        'direct_groups' => 0,
        'queued_requests' => 0,
        'collection_windows' => 0,
        'requested_wait_us' => 0,
        'collected_requests' => 0,
        'collected_bytes' => 0,
        'max_collected_requests' => 0
    ];

    private function queueDir(): string {
        $dir = $this->dir . '/group';
        self::assertLocalType($dir, true);
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) throw new StorageError('Create group queue');
        return $dir;
    }

    private function groupResult(string $dir, string $id, array $result): void {
        // Results are volatile notifications, not the durable commit record.
        $p = $dir . '/result-' . $id;
        $tmp = $dir . '/.result-' . bin2hex(random_bytes(16));
        $bytes = $this->seal('result:' . $id, Codec::encode($result));
        if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $p)) {
            @unlink($tmp);
            throw new StorageError('Write group result');
        }
    }

    private function readGroupResult(string $dir, string $id): ?array {
        $p = $dir . '/result-' . $id;
        self::assertLocalType($p);
        clearstatcache(true, $p);
        if (!is_file($p)) return null;
        $b = @file_get_contents($p);
        if ($b === false) throw new StorageError('Read group result');
        return Codec::decode($this->unseal('result:' . $id, $b));
    }

    private function leadGroup(string $dir, callable $plan): void {
        // Brief collection window OUTSIDE the commit lock; no resident daemon.
        // Do not impose a batching delay on a lone writer. If work is already
        // queued, allow a short bounded collection window (BoltDB Batch model).
        $pending = glob($dir . '/request-*') ?: [];
        $depth = count($pending);
        $window = $depth > 1 && $depth < 64 ? 500 : 0;
        if ($this->adaptiveLocalGroup) {
            $bytes = 0;
            // Approximate pressure only: paths may be stale or disappear.
            if ($depth >= 2 && $depth < 16)
                foreach ($pending as $p) {
                    if (!preg_match('/\Arequest-[0-9a-f]{32}\z/D', basename($p))) continue;
                    self::assertLocalType($p);
                    $n = @filesize($p);
                    if ($n !== false) $bytes += $n;
                    if ($bytes >= 2097152) break;
                }
            $window = LocalBatchPolicy::windowUs($depth, $bytes);
        }
        if ($window > 0) {
            $this->groupMetrics['collection_windows']++;
            $this->groupMetrics['requested_wait_us'] += $window;
            usleep($window);
        }
        if ($this->failpoint)($this->failpoint)('before_group_collect');
        $requests = [];
        $bytes = 0;
        $paths = glob($dir . '/request-*') ?: [];
        sort($paths, SORT_STRING);
        foreach ($paths as $p) {
            $id = substr(basename($p), 8);
            if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) continue;
            // NFS flock emulates a whole-file write lock: LOCK_EX requires a
            // writable descriptor. r+b never creates or truncates the request.
            self::assertLocalType($p);
            $f = @fopen($p, 'r+b');
            if ($f === false) continue;
            try {
                $blocked = 0;
                if (flock($f, LOCK_EX | LOCK_NB, $blocked)) {
                    @unlink($p);
                    @unlink($dir . '/result-' . $id);
                    continue;
                }
                if (!$blocked) throw new StorageError('Inspect group owner lock');
                // Already answered: a leader stopped between the notification and the removal below.
                if ($this->readGroupResult($dir, $id) !== null) {
                    @unlink($p);
                    continue;
                }
                $size = fstat($f)['size'];
                if ($size > 2097249) throw new StorageError('Oversized group request');
                if (count($requests) >= 64 || ($requests && $bytes + $size > 2097152)) break;
                $raw = stream_get_contents($f);
                if ($raw === false || strlen($raw) !== $size) throw new StorageError('Read group request');
                $raw = $this->unseal('request:' . $id, $raw);
                $digest = substr($raw, 0, 64);
                if (($raw[64] ?? '') !== "\n") throw new StorageError('Group request checksum header');
                $r = Codec::decode(Codec::checked($digest, substr($raw, 65)));
                if (($r['id'] ?? null) !== $id) throw new StorageError('Group request identity');
                $requests[$id] = $r;
                $bytes += $size;
            } finally {
                fclose($f);
            }
        }
        if (!$requests) return;
        $this->groupMetrics['collected_requests'] += count($requests);
        $this->groupMetrics['collected_bytes'] += $bytes;
        $this->groupMetrics['max_collected_requests'] = max(
            $this->groupMetrics['max_collected_requests'],
            count($requests)
        );
        $out = $this->publishGroupRequests($requests, $plan);
        // The result comes first: a request leaves the queue only once its owner can learn the outcome.
        foreach ($out as $id => $r) {
            $this->groupResult($dir, $id, $r);
            @unlink($dir . '/request-' . $id);
        }
        if ($this->failpoint)($this->failpoint)('after_group_notify');
    }

    // A request that has left the queue can no longer be met by a leader, so its owner does not wait for the
    // gate just to tidy up: under load that costs the next group. A request still queued is removed under the
    // gate, so that no leader is reading it meanwhile. Orphaned results are removed by collect().
    private function withdrawGroupRequest(string $dir, string $id): void {
        $path = $dir . '/request-' . $id;
        while (true) {
            clearstatcache(true, $path);
            if (!file_exists($path)) break;
            $gate = $this->maintenanceLock('group.lock', LOCK_EX | LOCK_NB);
            if ($gate !== null) {
                try {
                    @unlink($path);
                } finally {
                    $gate->release();
                }
                break;
            }
            usleep(500);
        }
        @unlink($dir . '/result-' . $id);
    }

    // Shared by queued and uncontended execution: identical recovery barrier,
    // object fsync, directory fsync, HEAD publication and outcome mapping.
    private function publishGroupRequests(array $requests, callable $plan): array {
        $f = $this->lock(LOCK_EX);
        $out = [];
        try {
            // Re-establish directory durability if the previous leader died after rename.
            // This also makes recovery of a previously published group safe to acknowledge.
            $this->syncDir($this->dir);
            $head = $this->readHead();
            if ($head !== null) $this->markInitialized();
            $this->deferObjectDirSync = true;
            $this->objectDirDirty = false;
            [$next, $out] = $plan($head, $requests);
            // Durable object names must precede any HEAD rename.
            $this->finishObjectBatch();
            if ($next !== null) {
                $this->publishLocked($next);
                $this->groupMetrics['groups_published']++;
                foreach ($out as $r)
                    if (($r['head'] ?? null) === $next) $this->groupMetrics['transactions_published']++;
            } else {
                $this->groupMetrics['groups_resolved']++;
            }
            if ($this->failpoint)($this->failpoint)('after_group_publish');
        } catch (\Throwable $e) {
            // Windows publishes one request at a time, and a refused file means that none of it was published.
            if ($e instanceof StorageBusy && PHP_OS_FAMILY === 'Windows') throw $e;
            // Conservative: a lost acknowledgement must never be treated as an abort.
            foreach ($requests as $id => $_) $out[$id] = ['status' => 'unknown', 'message' => $e->getMessage()];
        } finally {
            $this->deferObjectDirSync = false;
            $this->objectDirDirty = false;
            flock($f, LOCK_UN);
            fclose($f);
        }
        return $out;
    }

    private function groupOutcome(array $r): string {
        if ($r['status'] === 'ok') return $r['head'];
        if ($r['status'] === 'conflict') throw new Conflict($r['message']);
        throw new UnknownCommit($r['message']);
    }

    public function groupPublish(array $request, callable $plan): string {
        $this->requireWritable();
        $id = $request['id'];
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) throw new StorageError('Bad transaction id');
        $bytes = Codec::encode($request);
        if (strlen($bytes) > 2097152) throw new StorageError('Oversized group request');
        // Windows flock is mandatory: a leader cannot read a request that its owner
        // holds locked. No queue there; each writer publishes alone under commit.lock.
        if (PHP_OS_FAMILY === 'Windows') {
            $this->groupMetrics['direct_groups']++;
            return $this->groupOutcome($this->publishGroupRequests([$id => $request], $plan)[$id]);
        }
        $dir = $this->queueDir();
        // Uncontended local caller can execute its batch synchronously under
        // the SAME gate. Never bypass pending requests or failpoint tests.
        // Other callers may enqueue during this commit and are served next.
        if ($this->fastLocalGroup && $this->failpoint === null) {
            $gate = $this->maintenanceLock('group.lock', LOCK_EX | LOCK_NB);
            if ($gate !== null) {
                try {
                    if (glob($dir . '/request-*') === []) {
                        $this->groupMetrics['direct_groups']++;
                        $out = $this->publishGroupRequests([$id => $request], $plan);
                        return $this->groupOutcome($out[$id]);
                    }
                } finally {
                    $gate->release();
                }
            }
        }
        $bytes = $this->seal('request:' . $id, Codec::id($bytes) . "\n" . $bytes);
        $this->groupMetrics['queued_requests']++;
        $path = $dir . '/request-' . $id;
        $tmp = $dir . '/.request-' . $id;
        $f = @fopen($tmp, 'xb');
        if ($f === false) throw new StorageError('Create group request');
        $published = false;
        try {
            if (!flock($f, LOCK_EX)) throw new StorageError('Lock group request');
            for ($i = 0, $n = strlen($bytes); $i < $n;) {
                $w = fwrite($f, substr($bytes, $i));
                if (!$w) throw new StorageError('Write group request');
                $i += $w;
            }
            if (!fflush($f)) throw new StorageError('Flush group request');
            // The owner retains this open handle while peers consume the file.
            // Close-to-open alone cannot establish visibility before close.
            if ($this->durable) {
                if (!fsync($f)) throw new StorageError('Sync group request');
                $this->syncMetrics['file_syncs']++;
            }
            // NFS may complete a rename but return an error to the caller.
            // From the attempt onward a peer might already have consumed it.
            $published = true;
            if (!@rename($tmp, $path)) throw new UnknownCommit('Group request publication uncertain');
            while (true) {
                $r = $this->readGroupResult($dir, $id);
                if ($r !== null) return $this->groupOutcome($r);
                $gate = $this->maintenanceLock('group.lock', LOCK_EX | LOCK_NB);
                if ($gate !== null) {
                    try {
                        if ($this->readGroupResult($dir, $id) === null) $this->leadGroup($dir, $plan);
                    } finally {
                        $gate->release();
                    }
                } else usleep(500);
            }
        } catch (Conflict|UnknownCommit $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($published) throw new UnknownCommit('Group outcome unknown', 0, $e);
            throw $e;
        } finally {
            // Never replay a rejected request.
            if ($published) {
                try {
                    $this->withdrawGroupRequest($dir, $id);
                } catch (\Throwable) {
                    /* stale queue files are collected after owner closes */
                }
            }
            @unlink($tmp);
            fclose($f);
        }
    }
}

// Legacy PHP type names; native declarations above are authoritative.
