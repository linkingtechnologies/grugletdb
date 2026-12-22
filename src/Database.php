<?php

declare(strict_types=1);

namespace GrugletDB;

// The key-value database: snapshots, optimistic transactions, commits, history, compaction and garbage collection over an Engine and an ObjectStore.
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/Clock.php';
require_once __DIR__ . '/Instant.php';
require_once __DIR__ . '/Transaction.php';
require_once __DIR__ . '/RemoteHistory.php';
require_once __DIR__ . '/BinaryEngine.php';
require_once __DIR__ . '/CompactionPolicy.php';
require_once __DIR__ . '/ManifestMetadata.php';

final class Database {
    public function __construct(
        public readonly ObjectStore $objects,
        public readonly CommitStore $commits,
        public readonly IndexEngine $engine,
        public readonly int $compactThreshold = 32,
        public readonly bool $groupCommit = false,
        public readonly int $collectEvery = 0,
        public readonly int $retain = 64,
        public readonly Clock $clock = new SystemClock()
    ) {
        if (!$engine instanceof BinaryLsm) throw new StorageError('A binary engine is required');
        if ($objects instanceof S3Store || $commits instanceof S3Store) {
            if ($objects !== $commits)
                throw new StorageError('v7 requires a single binary S3 backend');
        }
        $this->metadata = new ManifestMetadata($objects);
        if ($compactThreshold < 0 || $compactThreshold === 1) throw new \InvalidArgumentException("compactThreshold");
        if ($collectEvery < 0) throw new \InvalidArgumentException('collectEvery');
        if ($retain < 1) throw new \InvalidArgumentException('retain');
    }

    public ?Journal $journal = null;

    // Opt-in incremental CSV journal (docs/JOURNAL.md); never loaded unless requested.
    public function attachJournal(string $dir, bool $sync = false): Journal {
        require_once __DIR__ . '/Journal.php';
        return $this->journal = new Journal($this, $dir, $sync);
    }

    public ?string $maintenanceError = null;
    public array $compactionMetrics = [
        'published' => 0,
        'input_runs' => 0,
        'input_records' => 0,
        'output_records' => 0,
        'max_input_records' => 0,
        'planned_input_bytes' => 0,
        'max_planned_input_bytes' => 0,
        'byte_budget_exceeded' => 0
    ];
    public array $transactionMetrics = [
        'opened' => 0,
        'read_only_commits' => 0,
        'write_commits' => 0,
        'conflicts' => 0,
        'unknown_commits' => 0,
        'commit_errors' => 0,
        'rollbacks' => 0,
        'cas_retries' => 0,
        'commit_ns' => 0
    ];
    public array $validationMetrics = ['range_fast' => 0, 'range_compare' => 0, 'group_base_hits' => 0,
        'group_manifest_reads' => 0, 'group_manifest_reuses' => 0];

    private static function protectStores(ObjectStore $objects, CommitStore $commits): ?Lease {
        $held = [];
        try {
            if ($objects instanceof MaintenanceStore) $held[] = $objects->protect();
            if ($commits !== $objects && $commits instanceof MaintenanceStore) $held[] = $commits->protect();
        } catch (\Throwable $e) {
            (new LeaseGroup($held))->release();
            throw $e;
        }
        return $held ? new LeaseGroup($held) : null;
    }

    public function protect(): ?Lease {
        return self::protectStores($this->objects, $this->commits);
    }

    public readonly ManifestMetadata $metadata;
    private ?string $cachedHead = null;
    private ?array $cachedState = null;
    public array $stateMetrics = ['reads' => 0, 'hits' => 0, 'fresh_reads' => 0];

    public function state(?string $head, bool $fresh = false): array {
        if ($head === null) return $this->engine->empty();
        // One immutable decoded state per Database, keyed by the exact
        // snapshot ID. Never cache HEAD itself or extend remote caching.
        $cache = $this->engine instanceof BinaryLsm
            && ($this->engine->packedWrites() || ($this->objects instanceof LocalStore
                && $this->objects === $this->commits));
        if (!$fresh && $cache && $this->cachedHead === $head && $this->cachedState !== null) {
            $this->stateMetrics['hits']++;
            return $this->cachedState;
        }
        // Invalidate a cached state when explicitly verifying its objects.
        if ($fresh && $this->cachedHead === $head) {
            $this->cachedHead = null;
            $this->cachedState = null;
        }
        $this->stateMetrics[$fresh ? 'fresh_reads' : 'reads']++;
        $state = $this->metadata->read($head, $this->engine->name(), $fresh)['state'];
        if (!$fresh && $cache) {
            $this->cachedHead = $head;
            $this->cachedState = $state;
        }
        return $state;
    }

    public function manifest(?string $parent, array $state, ?string $tx, ?array $txs = null): string {
        $previous = $parent === null ? null : Codec::decode($this->objects->get($parent));
        return $this->buildManifest($parent, $state, $tx, $txs, $previous);
    }

    private function buildManifest(?string $parent,array $state,?string $tx,?array $txs,?array $previous): string {
        $now = max($this->clock->nowMicros(), ($previous['time_us'] ?? 0) + 1);
        $m = [
            'format' => ManifestMetadata::FORMAT,
            'engine' => $this->engine->name(),
            'parent' => $parent,
            'tx' => $tx,
            'time_us' => $now,
            'state' => $this->metadata->pack($state),
            'sql_index_format' => 'O1'
        ];
        if ($txs !== null) $m['txs'] = $txs;
        return $this->objects->put(Codec::encode($m));
    }

    public function compact(int $minimumRuns = 2, bool $tiered = false): bool {
        if ($this->objects instanceof S3Store)
            return $this->objects->withWriter(fn () => $this->compactInner($minimumRuns, $tiered));
        return $this->compactInner($minimumRuns, $tiered);
    }

    private function compactInner(int $minimumRuns, bool $tiered): bool {
        if (!$this->engine instanceof PreparedEngine) throw new \LogicException('Unsupported');
        $lease = $this->protect();
        try {
            $work = function () use ($minimumRuns, $tiered): bool {
                $head = $this->commits->head();
                if ($head === null) return false;
                $base = $this->state($head);
                if (count($base['runs']) < $minimumRuns) return false;
                $plannedBytes = null;
                $budget = 0;
                $stage = fn (callable $build): array =>
                    $this->objects instanceof LocalStore && $this->objects === $this->commits
                        ? $this->objects->stageCompactionObjects($build) : $build();
                if ($tiered && $this->engine instanceof BinaryLsm && $minimumRuns >= 8) {
                    if ($this->objects instanceof LocalStore && $this->objects === $this->commits) {
                        $budget = $this->objects->compactionByteBudget();
                        if ($budget > 0) {
                            $sizes = $this->objects->storedRunBytes($base['runs']);
                            [$offset, $length] = CompactionPolicy::selectBytes($sizes, $minimumRuns, $budget);
                            $plannedBytes = array_sum(array_slice($sizes, $offset, $length));
                        } else [$offset, $length] = CompactionPolicy::selectAdaptive($base['runs'], $minimumRuns);
                    } else [$offset, $length] = CompactionPolicy::select($base['runs']);
                    $merged = $stage(fn () => $this->engine->compactSlice($base, $offset, $length));
                } else {
                    $offset = 0;
                    $length = count($base['runs']);
                    $merged = $stage(fn () => $this->engine->compact($base));
                }
                $recordMetrics = function () use ($base, $merged, $offset, $length, $plannedBytes, $budget): void {
                    if (!$this->engine instanceof BinaryLsm) return;
                    $input = array_sum(array_column(array_slice($base['runs'], $offset, $length), 'count'));
                    $output = array_sum(array_column($merged['runs'], 'count')) - array_sum(
                        array_column($base['runs'], 'count')
                    ) + $input;
                    $this->compactionMetrics['published']++;
                    $this->compactionMetrics['input_runs'] += $length;
                    $this->compactionMetrics['input_records'] += $input;
                    $this->compactionMetrics['output_records'] += $output;
                    $this->compactionMetrics['max_input_records'] = max(
                        $this->compactionMetrics['max_input_records'],
                        $input
                    );
                    if ($plannedBytes !== null) {
                        $this->compactionMetrics['planned_input_bytes'] += $plannedBytes;
                        $this->compactionMetrics['max_planned_input_bytes'] = max(
                            $this->compactionMetrics['max_planned_input_bytes'],
                            $plannedBytes
                        );
                        if ($plannedBytes > $budget) $this->compactionMetrics['byte_budget_exceeded']++;
                    }
                };
                // A concurrent writer may prepend runs while the merge is being built.
                // Rebase only if the complete old run list is still the exact suffix.
                // A competing compaction invalidates this merge; never resurrect old data.
                $build = function (?string $current) use ($base, $merged, $head): string {
                    $now = $current === $head ? $base : $this->state($current);
                    $n = count($base['runs']);
                    $extra = count($now['runs']) - $n;
                    if ($extra < 0 || !ManifestMetadata::sameRuns(array_slice($now['runs'], $extra), $base['runs']))
                        throw new Conflict('Compaction base replaced');
                    $state = ['runs' => array_merge(array_slice($now['runs'], 0, $extra), $merged['runs'])];
                    return $this->manifest($current, $state, null);
                };
                try {
                    if ($this->commits instanceof CoordinatedCommitStore) {
                        $this->commits->publish($build);
                        $recordMetrics();
                        return true;
                    }
                    for ($i = 0; $i < 8; $i++) {
                        $current = $this->commits->head();
                        $next = $build($current);
                        if ($this->commits->compareAndSwap($current, $next)) {
                            $recordMetrics();
                            return true;
                        }
                    }
                    return false;
                } catch (Conflict) {
                    return false;
                }
            };
            return $this->objects instanceof MaintenanceStore ? $this->objects->tryCompaction($work) : $work();
        } finally {
            $lease?->release();
        }
    }

    public function maintainAfterCommit(): void {
        if ($this->compactThreshold === 0 || !$this->engine instanceof PreparedEngine) return;
        try {
            $this->compact($this->compactThreshold, true);
            $this->maintenanceError = null;
        } catch (\Throwable $e) {
            $this->maintenanceError = $e->getMessage();
        }
    }

    /**
     * Automatic GC for local stores, run after a successful write commit once this
     * transaction has released its own lease. It never blocks: while any other
     * reader or writer is active it is skipped and retried on a later commit.
     */
    public function collectIfDue(): void {
        $store = $this->objects;
        if ($this->collectEvery === 0 || !$store instanceof LocalStore || $store !== $this->commits) return;
        try {
            if (!$store->collectionDue($this->collectEvery)) return;
            $result = $this->collect($this->retain);
            if (!$result['busy']) $store->collectionDone($result['retained']);
        } catch (\Throwable $e) {
            // The commit already succeeded: maintenance must not turn it into an error.
            $this->maintenanceError = $e->getMessage();
        }
    }

    public function collect(int $retain = 8): array {
        if ($retain < 1) throw new \InvalidArgumentException('retain');
        if (!$this->objects instanceof MaintenanceStore || $this->objects !== $this->commits)
            throw new \LogicException('GC requires coordinated maintenance backend');
        // Retained snapshots share most runs: verify each run descriptor once per collection.
        $mark = function (?string $head, array $ids) use ($retain): array {
            $pins = $this->objects instanceof LocalStore ? $this->objects->checkpoints() : [];
            $roots = CheckpointRoots::readReferencedManifests(
                $head,
                $pins,
                fn ($id) => Codec::decode($this->objects->get($id))
            );
            // Preserve a contiguous chain to every pin, not merely its root, for incremental archive catch-up.
            $pending = array_fill_keys(array_column($pins, 'manifest_id'), true);
            $live = [];
            $i = 0;
            while ($head !== null && ($i < $retain || $pending)) {
                if (!isset($ids[$head])) {
                    if ($i === 0 || $pending) throw new StorageError('Missing retained history');
                    break;
                }
                if (isset($live[$head])) throw new StorageError('Manifest cycle');
                $m = $roots[$head] ?? Codec::decode($this->objects->get($head));
                $live[$head] = true;
                foreach ($this->engine->objects($this->state($head, true)) as $id) {
                    if (!isset($live[$id])) $this->objects->get($id);
                    $live[$id] = true;
                }
                unset($pending[$head]);
                $head = $m['parent'] ?? null;
                $i++;
            }
            if ($pending) throw new StorageError('Checkpoint not in current lineage');
            return $live;
        };
        return $this->metadata->verifyingOnce(fn () => $this->objects->collect($mark));
    }

    /** Non-destructive verified inventory; preserves all history, never authorizes deletion. */
    public function remoteReachability(): array {
        return RemoteHistory::reachability($this);
    }

    public function rangeRows(array $state, ?string $lo, ?string $hi, bool $reverse = false): iterable {
        yield from $this->engine->range($state, $lo, $hi, $reverse);
    }

    public static function inRange(string $key, ?string $lo, ?string $hi): bool {
        return ($lo === null || strcmp($key, $lo) >= 0) && ($hi === null || strcmp($key, $hi) < 0);
    }

    // Exact comparison of visible key/value pairs, including phantom inserts and deletions.
    public function sameRange(array $a, array $b, ?string $lo, ?string $hi): bool {
        // Identical ordered immutable runs intersecting the interval imply identical
        // visible values, including tombstones. Changed/compacted overlapping runs
        // still require an exact comparison. Bounds are authenticated metadata.
        if ($this->engine instanceof BinaryLsm) {
            $lower = $lo === null ? null : bin2hex($lo);
            $upper = $hi === null ? null : bin2hex($hi);
            $relevant = static fn (array $state) => array_values(
                array_filter(
                    $state['runs'],
                    static fn ($r) => ($lower === null || strcmp($r['max'], $lower) >= 0)
                        && ($upper === null || strcmp($r['min'], $upper) < 0)
                )
            );
            if (ManifestMetadata::sameRuns($relevant($a), $relevant($b))) {
                $this->validationMetrics['range_fast']++;
                return true;
            }
        }
        $this->validationMetrics['range_compare']++;
        $x = $this->rangeRows($a, $lo, $hi);
        $y = $this->rangeRows($b, $lo, $hi);
        while ($x->valid() && $y->valid()) {
            if ((string) $x->key() !== (string) $y->key() || $x->current() !== $y->current()) return false;
            $x->next();
            $y->next();
        }
        return !$x->valid() && !$y->valid();
    }

    // One ordered batch of compatible transactions, one immutable run and one HEAD.
    public function planGroup(?string $head, array $requests): array {
        if (!$this->engine instanceof BinaryLsm) throw new \LogicException('Group requires binary engine');
        // A group holds a stable head under the publication protocol. Read its
        // immutable manifest once for state expansion, history and timestamp.
        $previous = $head === null ? null : Codec::decode($this->objects->get($head));
        if ($previous !== null) $this->validationMetrics['group_manifest_reads']++;
        $state = $previous === null ? $this->engine->empty()
            : $this->metadata->decodeManifest($previous,$this->engine->name())['state'];
        $overlay = [];
        $accepted = [];
        $out = [];
        $baseReads = [];
        // Collect the necessary history once. A live transaction holds a maintenance
        // lease, so its original snapshot cannot disappear while queued.
        $needed = [];
        foreach ($requests as $r) $needed[$r['snapshot'] ?? ''] = true;
        $seen = [];
        $prior = [];
        $h = $head;
        while ($h !== null && $needed) {
            if ($h === $head) {
                $m = $previous;
                $this->validationMetrics['group_manifest_reuses']++;
            } else {
                $m = Codec::decode($this->objects->get($h));
                $this->validationMetrics['group_manifest_reads']++;
            }
            $seen[$h] = true;
            foreach (array_merge(isset($m['tx']) ? [$m['tx']] : [], $m['txs'] ?? []) as $id)
                if (isset($requests[$id])) $prior[$id] = $h;
            unset($needed[$h]);
            $h = $m['parent'] ?? null;
        }
        if ($h === null) $seen[''] = true;
        foreach ($requests as $id => $r) {
            if (isset($prior[$id])) {
                $out[$id] = ['status' => 'ok', 'head' => $prior[$id]];
                continue;
            }
            $snapshot = $r['snapshot'];
            if ($snapshot !== $head && !isset($seen[$snapshot ?? '']))
                throw new StorageError('Group snapshot not in history');
            $conflict = $r['scanned'] && ($snapshot !== $head || $accepted);
            foreach ($r['ranges'] ?? [] as [$a, $b]) {
                if ($conflict) break;
                $lo = $a === null ? null : base64_decode($a, true);
                $hi = $b === null ? null : base64_decode($b, true);
                if ($snapshot !== $head && !$this->sameRange($this->state($snapshot), $state, $lo, $hi)) {
                    $conflict = true;
                    break;
                }
                foreach ($overlay as $k => $v)
                    if (self::inRange(substr($k, 2), $lo, $hi)) {
                        $conflict = true;
                        break;
                    }
            }
            foreach ($r['reads'] as [$key, $val]) {
                $k = 'k:' . base64_decode($key, true);
                $v = $val === null ? null : base64_decode($val, true);
                if ($conflict) break;
                if (array_key_exists($k, $overlay)) $current = $overlay[$k];
                elseif ($snapshot === $head) continue; // read from the very state this group extends
                else {
                    if (!array_key_exists($k, $baseReads)) $baseReads[$k] = $this->engine->get($state, substr($k, 2));
                    else $this->validationMetrics['group_base_hits']++;
                    $current = $baseReads[$k];
                }
                if ($current !== $v) {
                    $conflict = true;
                    break;
                }
            }
            if ($conflict) {
                $out[$id] = ['status' => 'conflict', 'message' => 'Group read/write or scan conflict'];
                continue;
            }
            foreach ($r['writes'] as [$key, $val])
                $overlay['k:' . base64_decode($key, true)] = $val === null ? null : base64_decode($val, true);
            $accepted[] = $id;
        }
        if (!$accepted) return [null, $out];
        $next = $this->engine->attach($state, $this->engine->prepare($overlay));
        $manifest = $this->buildManifest($head, $next, null, $accepted, $previous);
        if ($previous !== null) $this->validationMetrics['group_manifest_reuses']++;
        foreach ($accepted as $id) $out[$id] = ['status' => 'ok', 'head' => $manifest];
        return [$manifest, $out];
    }

    // Optional single-key read/modify/write. The callback must be retry-safe.
    public function mutateKey(string $key, callable $mutate, int $maxRetries = 100): ?string {
        if ($maxRetries < 0) throw new \InvalidArgumentException('maxRetries');
        $work = function () use ($key, $mutate, $maxRetries): ?string {
            for ($i = 0;; $i++) {
                $t = $this->begin();
                $value = $mutate($t->get($key));
                if ($value === null) $t->delete($key);
                elseif (is_string($value)) $t->put($key, $value);
                else throw new \InvalidArgumentException('Mutator must return string or null');
                try {
                    return $t->commit();
                } catch (Conflict $e) {
                    if ($i >= $maxRetries) throw $e;
                    $this->clock->sleepMicros($this->clock->randomInt(50, min(5000, 100 * ($i + 1))));
                }
            }
        };
        return $this->commits instanceof KeyLockStore ? $this->commits->withKeyLock($key, $work) : $work();
    }

    public function begin(): Transaction {
        return new Transaction($this);
    }

    public const HISTORY_COLLECTED = 'Snapshot not available: history was collected (see checkpoints and collectEvery)';

    // Newest first, from HEAD down the parent chain. Ends silently where garbage collection removed older history.
    public function history(int $limit = 100): array {
        if ($limit < 1) throw new \InvalidArgumentException('limit must be at least 1');
        $lease = $this->protect();
        try {
            $out = [];
            $id = $this->commits->head();
            while ($id !== null && count($out) < $limit) {
                try {
                    $m = Codec::decode($this->objects->get($id));
                } catch (StorageError $e) {
                    if ($out) break;
                    throw $e;
                }
                $us = (int) ($m['time_us'] ?? 0);
                $tx = $m['tx'] ?? (isset($m['txs']) && $m['txs'] ? implode(',', $m['txs']) : null);
                $out[] = ['snapshot' => $id, 'parent' => $m['parent'] ?? null, 'time_us' => $us,
                    'time' => Instant::format($us), 'tx' => $tx];
                if (array_key_exists('history_truncated', $m)) break;
                $id = $m['parent'] ?? null;
            }
            return $out;
        } finally {
            $lease?->release();
        }
    }

    // Manifest id for a time travel clause: kind is timestamp (value in microseconds), snapshot or checkpoint.
    public function resolveSnapshot(string $kind, string|int $value): string {
        $lease = $this->protect();
        try {
            if ($kind === 'checkpoint') {
                if (!($this->commits instanceof LocalStore)) throw new StorageError('Checkpoints are not available for this store');
                $pin = $this->commits->checkpoints()['cp:' . $value] ?? throw new StorageError('Unknown checkpoint: ' . $value);
                return $pin['manifest_id'];
            }
            if ($kind === 'snapshot') {
                try {
                    $m = Codec::decode($this->objects->get($value));
                } catch (StorageError) {
                    throw new StorageError(self::HISTORY_COLLECTED);
                }
                if (!is_array($m) || !array_key_exists('parent', $m)) throw new StorageError('Not a snapshot: ' . $value);
                return $value;
            }
            $id = $this->commits->head();
            if ($id === null) throw new StorageError('No commit at or before ' . Instant::format((int) $value));
            while (true) {
                try {
                    $m = Codec::decode($this->objects->get($id));
                } catch (StorageError) {
                    throw new StorageError(self::HISTORY_COLLECTED);
                }
                if ((int) ($m['time_us'] ?? 0) <= $value) return $id;
                if (array_key_exists('history_truncated', $m)) throw new StorageError(self::HISTORY_COLLECTED);
                $id = $m['parent'] ?? null;
                if ($id === null) throw new StorageError('No commit at or before ' . Instant::format((int) $value));
            }
        } finally {
            $lease?->release();
        }
    }

    public function backup(ObjectStore $destObjects, CommitStore $destHead, ?string $snapshot = null): ?string {
        return $this->objects instanceof FreshReadStore
            ? $this->objects->withFreshReads(fn () => $this->backupFresh($destObjects, $destHead, $snapshot))
            : $this->backupFresh($destObjects, $destHead, $snapshot);
    }

    private function backupFresh(ObjectStore $destObjects, CommitStore $destHead, ?string $snapshot): ?string {
        if ($this->objects instanceof S3Store || $destObjects instanceof S3Store || $destHead instanceof S3Store)
            throw new StorageError('v8 backup remapping not supported');
        // A snapshot references content IDs. Reject different domains BEFORE copying any plaintext.
        $sourceDomain = $this->objects instanceof ObjectIdentityStore
            ? $this->objects->identityDomain()
            : 'plain-sha256';
        $destDomain = $destObjects instanceof ObjectIdentityStore ? $destObjects->identityDomain() : 'plain-sha256';
        if ($sourceDomain !== $destDomain)
            throw new StorageError('Backup encryption domain mismatch; explicit migration required');
        if ($sourceDomain !== 'plain-sha256' && $destObjects !== $destHead)
            throw new StorageError('Encrypted backup requires coordinated destination');
        $lease = $this->protect();
        $destLease = null;
        try {
            $destLease = self::protectStores($destObjects, $destHead);
            if ($destHead->head() !== null) throw new StorageError('Backup destination must be empty');
            $snapshot ??= $this->commits->head();
            if ($snapshot === null) return null;
            // Shared maintenance leases protect source and destination throughout the copy.
            foreach ($this->engine->objects($this->state($snapshot, true)) as $id) {
                if ($destObjects->put($this->objects->get($id)) !== $id) throw new StorageError('Backup checksum');
            }
            if ($destObjects->put($this->objects->get($snapshot)) !== $snapshot)
                throw new StorageError('Backup manifest checksum');
            if (!$destHead->compareAndSwap(null, $snapshot)) throw new Conflict('Destination changed');
            return $snapshot;
        } finally {
            $destLease?->release();
            $lease?->release();
        }
    }

    // Resolve a transaction ID against retained manifest history (not available prior to a restored snapshot).
    public function committed(string $txid): ?bool {
        return $this->objects instanceof FreshReadStore
            ? $this->objects->withFreshReads(fn () => $this->committedFresh($txid))
            : $this->committedFresh($txid);
    }

    private function committedFresh(string $txid): ?bool {
        $lease = $this->protect();
        try {
            // A durable queued request can commit later even if the submitting process died.
            // Capture HEAD and pending/receipt state from the same atomic control record.
            if ($this->commits instanceof S3Store) {
                DistributedControl::checkToken($txid);
                $c = $this->commits->control();
                $k = 't:' . $txid;
                if (isset($c['queue'][$k])) return null;
                $head = $c['head'];
            } elseif ($this->commits instanceof LocalStore) {
                // A visible HEAD after an uncertain rename is not necessarily
                // durable. Reconcile only after a successful recovery barrier.
                try {
                    $head = $this->commits->durableHead();
                } catch (StorageError) {
                    return null;
                }
            } else $head = $this->commits->head();
            while ($head !== null) {
                try {
                    $m = Codec::decode($this->objects->get($head));
                } catch (StorageError) {
                    return null;
                }
                if (($m['tx'] ?? null) === $txid || in_array($txid, $m['txs'] ?? [], true)) return true;
                if (array_key_exists('history_truncated', $m)) return null;
                $head = $m['parent'] ?? null;
            }
            return $this->commits instanceof S3Store ? null : false;
        } finally {
            $lease?->release();
        }
    }
}

function openDatabase(
    string $engine,
    ObjectStore&CommitStore $store,
    int $compactThreshold = 32,
    int $collectEvery = 0,
    int $retain = 64,
    ?string $journal = null,
    bool $journalSync = false
): Database {
    // Every legacy engine name is an alias of the canonical manifest v4 / O1 layout.
    if (!in_array($engine, ['lsm-binary', 'lsm-group', 'lsm-packed', 'lsm-o1'], true))
        throw new \InvalidArgumentException('Unknown engine');
    $db = new Database(
        $store,
        $store,
        new BinaryLsm($store, packTarget: 262144),
        $compactThreshold,
        true,
        $collectEvery,
        $retain
    );
    if ($journal !== null) $db->attachJournal($journal, $journalSync);
    return $db;
}

// Legacy PHP type names; native declarations above are authoritative.
