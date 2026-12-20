<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// One optimistic transaction over a Database snapshot (split from Database.php; behaviour unchanged).
final class Transaction {
    private array $reads = [], $writes = [], $ranges = [];
    // Highest tentatively written live key of a range, so that allocating the next rowid of a table does not
    // walk every write of a big transaction. Dropped whenever a write could have been removed or undone.
    private array $maxWrites = [];
    // Sorted prefixed keys of $writes (null: rebuild), plus keys added since, so that a range read does not
    // walk every write of a big transaction.
    private ?array $wsorted = null;
    private array $wnew = [];
    private ?array $statementUndo = null;
    private bool $scanned = false, $closed = false;
    private array $baseState;
    private ?Lease $lease = null;
    public readonly ?string $snapshot;
    public readonly string $id;
    public int $casRetries = 0;
    private bool $remotePinned = false;
    private int $remotePinPid;

    public function __construct(private Database $db, ?string $snapshot = null) {
        $this->remotePinPid = getmypid();
        $this->id = bin2hex($db->clock->randomBytes(16));
        $this->lease = $db->protect();
        $explicit = func_num_args() > 1;
        try {
            if ($db->commits instanceof S3Store) {
                $this->snapshot = $db->commits->acquireTransactionPin($this->id, $snapshot, $explicit);
                $this->remotePinned = true;
            } else $this->snapshot = $explicit ? $snapshot : $db->commits->head();
            $this->baseState = $db->state($this->snapshot);
            $db->transactionMetrics['opened']++;
        } catch (\Throwable $e) {
            $this->releaseProtection();
            throw $e;
        }
    }

    private function releaseProtection(): void {
        if ($this->remotePinned) {
            $this->remotePinned = false;
            if ($this->remotePinPid === getmypid())
                $this->db->commits->releaseClosedTransactionPin($this->id, $this->snapshot);
        }
        $this->lease?->release();
    }

    // Safety net for abandoned transactions; callers should commit() or rollback() explicitly.
    public function __destruct() {
        $this->releaseProtection();
    }

    private function __clone() {}

    public function __serialize(): array {
        throw new \LogicException("Transactions cannot be serialized");
    }

    private function active(): void {
        if ($this->closed) throw new \LogicException('Transaction closed');
    }

    public function get(string $key): ?string {
        $this->active();
        $k = 'k:' . $key;
        if (array_key_exists($k, $this->writes)) return $this->writes[$k];
        if (!array_key_exists($k, $this->reads)) $this->reads[$k] = $this->db->engine->get($this->baseState, $key);
        return $this->reads[$k];
    }

    private function rememberStatementWrite(string $key): void {
        if ($this->statementUndo === null || array_key_exists($key, $this->statementUndo)) return;
        $this->statementUndo[$key] = [array_key_exists($key, $this->writes), $this->writes[$key] ?? null];
    }

    public function put(string $key, string $value): void {
        $this->get($key);
        $k = 'k:' . $key;
        $this->rememberStatementWrite($k);
        if ($this->wsorted !== null && !array_key_exists($k, $this->writes)) $this->wnew[] = $k;
        $this->writes[$k] = $value;
        foreach ($this->maxWrites as $id => [$lo, $hi, $best])
            if (($best === null || strcmp($key, $best) > 0) && Database::inRange($key, $lo, $hi))
                $this->maxWrites[$id][2] = $key;
    }

    public function delete(string $key): void {
        $this->get($key);
        $k = 'k:' . $key;
        $this->rememberStatementWrite($k);
        if ($this->wsorted !== null && !array_key_exists($k, $this->writes)) $this->wnew[] = $k;
        $this->writes[$k] = null;
        $this->maxWrites = [];
    }

    private function sortedWriteKeys(): array {
        if ($this->wsorted === null) {
            $this->wsorted = array_map('strval', array_keys($this->writes));
            sort($this->wsorted, SORT_STRING);
            $this->wnew = [];
        } elseif ($this->wnew) {
            if (count($this->wnew) > 16) {
                $this->wsorted = array_merge($this->wsorted, $this->wnew);
                sort($this->wsorted, SORT_STRING);
            } else foreach ($this->wnew as $k) array_splice($this->wsorted, $this->lowerBound($this->wsorted, $k), 0, [$k]);
            $this->wnew = [];
        }
        return $this->wsorted;
    }

    // Index of the first element not below $key.
    private function lowerBound(array $a, string $key): int {
        $lo = 0;
        $hi = count($a);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if (strcmp($a[$mid], $key) < 0) $lo = $mid + 1; else $hi = $mid;
        }
        return $lo;
    }

    public function rows(): iterable {
        $this->active();
        $this->scanned = true;
        $writes = $this->writes;
        ksort($writes, SORT_STRING);
        $keys = array_keys($writes);
        $i = 0;
        $n = count($keys);
        foreach ($this->db->engine->rows($this->baseState) as $k => $v) {
            $k = (string) $k;
            $p = 'k:' . $k;
            while ($i < $n && strcmp($keys[$i], $p) < 0) {
                $w = $keys[$i++];
                if ($writes[$w] !== null) yield substr($w, 2) => $writes[$w];
            }
            if ($i < $n && $keys[$i] === $p) {
                $i++;
                if ($writes[$p] !== null) yield $k => $writes[$p];
            } else yield $k => $v;
        }
        while ($i < $n) {
            $w = $keys[$i++];
            if ($writes[$w] !== null) yield substr($w, 2) => $writes[$w];
        }
    }

    public function range(?string $lo, ?string $hi, bool $reverse = false): iterable {
        $this->active();
        if ($lo !== null && $hi !== null && strcmp($lo, $hi) >= 0) return [];
        // Register immediately, even when the caller consumes only a prefix or LIMIT 1.
        $this->ranges[serialize([$lo, $hi])] = [$lo, $hi];
        $sorted = $this->sortedWriteKeys();
        $from = $lo === null ? 0 : $this->lowerBound($sorted, 'k:' . $lo);
        $to = $hi === null ? count($sorted) : $this->lowerBound($sorted, 'k:' . $hi);
        $keys = $to > $from ? array_slice($sorted, $from, $to - $from) : [];
        $writes = [];
        foreach ($keys as $w) $writes[$w] = $this->writes[$w];
        if ($reverse) $keys = array_reverse($keys);
        return (function () use ($lo, $hi, $writes, $keys, $reverse) {
            $i = 0;
            $n = count($keys);
            foreach ($this->db->rangeRows($this->baseState, $lo, $hi, $reverse) as $k => $v) {
                $k = (string) $k;
                $p = 'k:' . $k;
                while ($i < $n && strcmp($keys[$i], $p) * ($reverse ? -1 : 1) < 0) {
                    $w = $keys[$i++];
                    if ($writes[$w] !== null) yield substr($w, 2) => $writes[$w];
                }
                if ($i < $n && $keys[$i] === $p) {
                    $i++;
                    if ($writes[$p] !== null) yield $k => $writes[$p];
                } else yield $k => $v;
            }
            while ($i < $n) {
                $w = $keys[$i++];
                if ($writes[$w] !== null) yield substr($w, 2) => $writes[$w];
            }
        })();
    }

    // How many keys of the snapshot lie in [$lo, $hi), counted up to $limit: advice for choosing between indexes.
    // It is not a read of the transaction (nothing is recorded for conflict detection) and ignores its own writes,
    // so nothing but the choice of a plan may depend on it.
    public function estimate(string $lo, string $hi, int $limit): int {
        $this->active();
        $n = 0;
        if ($limit > 0 && strcmp($lo, $hi) < 0)
            foreach ($this->db->rangeRows($this->baseState, $lo, $hi) as $_) if (++$n >= $limit) break;
        return $n;
    }

    public function lastInRange(string $lo, string $hi): ?array {
        $this->active();
        $best = null;
        $id = $lo . "\0\0" . $hi;
        if (!isset($this->maxWrites[$id])) {
            $top = null;
            foreach ($this->writes as $p => $v) {
                $k = substr($p, 2);
                if ($v !== null && Database::inRange($k, $lo, $hi) && ($top === null || strcmp($k, $top) > 0)) $top = $k;
            }
            $this->maxWrites[$id] = [$lo, $hi, $top];
        }
        $top = $this->maxWrites[$id][2];
        if ($top !== null) $best = [$top, $this->writes['k:' . $top]];
        foreach ($this->db->rangeRows($this->baseState, $lo, $hi, true) as $k => $v) {
            $k = (string) $k;
            if ($best !== null && strcmp($k, $best[0]) <= 0) break;
            if (array_key_exists('k:' . $k, $this->writes)) continue;
            $best = [$k, $v];
            break;
        }
        // A later insert above the visible maximum must invalidate allocation.
        $from = $best[0] ?? $lo;
        $this->ranges[serialize([$from, $hi])] = [$from, $hi];
        return $best;
    }

    // Roll back only this statement's tentative writes on failure. Keep reads
    // and scan dependencies conservatively, so caught errors cannot weaken OCC.
    public function atomicStatement(callable $work): mixed {
        $this->active();
        if ($this->statementUndo !== null) throw new \LogicException('Nested atomic statement');
        $this->statementUndo = [];
        try {
            return $work($this);
        } catch (\Throwable $e) {
            foreach ($this->statementUndo as $key => [$existed, $value]) {
                if ($existed) $this->writes[$key] = $value; else unset($this->writes[$key]);
            }
            $this->wsorted = null;
            $this->maxWrites = [];
            throw $e;
        } finally {
            $this->statementUndo = null;
        }
    }

    // Copy-on-write PHP array snapshots of tentative writes. Read dependencies
    // deliberately survive ROLLBACK TO to keep optimistic validation conservative.
    private array $savepoints = [];

    public function savepoint(string $name): void {
        $this->active();
        if (count($this->savepoints) >= 64) throw new \LogicException('Savepoint limit');
        $this->savepoints[] = [$name, $this->writes];
    }

    private function savepointIndex(string $name): int {
        for ($i = count($this->savepoints) - 1; $i >= 0; $i--) if ($this->savepoints[$i][0] === $name) return $i;
        throw new \LogicException('No such savepoint: ' . $name);
    }

    public function rollbackTo(string $name): void {
        $this->active();
        $i = $this->savepointIndex($name);
        $this->writes = $this->savepoints[$i][1];
        $this->wsorted = null;
        $this->maxWrites = [];
        $this->savepoints = array_slice($this->savepoints, 0, $i + 1);
    }

    public function releaseSavepoint(string $name): void {
        $this->active();
        $this->savepoints = array_slice($this->savepoints, 0, $this->savepointIndex($name));
    }

    public function savepointCount(): int {
        return count($this->savepoints);
    }

    public function rollback(): void {
        $this->active();
        $this->db->transactionMetrics['rollbacks']++;
        $this->closed = true;
        $this->releaseProtection();
    }

    /** Internal trusted batch encoding, same format as local group commit. */
    public function batchRequest(Database $db): array {
        $this->active();
        if ($this->db !== $db || !$this->writes || $this->statementUndo !== null)
            throw new \LogicException('Batch requires active write transactions of same database');
        $encode = static function (array $map): array {
            $out = [];
            foreach ($map as $k => $v) $out[] = [base64_encode(substr($k, 2)), $v === null ? null : base64_encode($v)];
            return $out;
        };
        return [
            'id' => $this->id,
            'snapshot' => $this->snapshot,
            'scanned' => $this->scanned,
            'ranges' => array_values(
                array_map(fn ($r) => array_map(fn ($v) => $v === null ? null : base64_encode($v), $r), $this->ranges)
            ),
            'reads' => $encode($this->reads),
            'writes' => $encode($this->writes)
        ];
    }

    public function commit(int $maxRetries = 100): ?string {
        $this->active();
        if ($this->writes && $this->db->objects instanceof S3Store) {
            try {
                return $this->db->objects->withWriter(fn () => $this->commitInner($maxRetries));
            } catch (\Throwable $e) {
                if (!$this->closed) {
                    $this->closed = true;
                    $this->releaseProtection();
                    if ($e instanceof UnknownCommit) $e->transactionId = $this->id;
                }
                throw $e;
            }
        }
        $wrote = (bool) $this->writes;
        $result = $this->commitInner($maxRetries);
        if ($wrote) {
            if ($this->db->journal !== null && $result !== null) $this->db->journal->record($this->writes, $result, $this->id);
            $this->db->collectIfDue();
        }
        return $result;
    }

    // The batch request if its encoding fits in $limit bytes, else null. A large transaction is told apart from the
    // lengths alone (never more than the encoded size), before a base64 and JSON copy of every write is built.
    private function requestWithin(int $limit): ?array {
        $bytes = 0;
        foreach ([$this->writes, $this->reads] as $map) {
            foreach ($map as $k => $v) {
                // Base64 of key and value and the punctuation of one [key, value] pair.
                $bytes += intdiv(4 * strlen($k) - 6, 3) + intdiv(4 * strlen($v ?? '') + 2, 3) + 6;
                if ($bytes > $limit) return null;
            }
        }
        $request = $this->batchRequest($this->db);
        return strlen(Codec::encode($request)) <= $limit ? $request : null;
    }

    private function commitInner(int $maxRetries): ?string {
        $this->active();
        $started = hrtime(true);
        $outcome = $this->writes ? 'write_commits' : 'read_only_commits';
        try {
            if (!$this->writes) return $this->snapshot;
            if (
                $this->db->groupCommit
                    && $this->db->commits instanceof S3Store
                    && $this->db->engine instanceof BinaryLsm
            ) {
                $request = $this->requestWithin(DistributedQueue::MAX_BYTES);
                if ($request !== null) {
                    $result = $this->db->commits->queuedPublish($request, $this->db->planGroup(...));
                    $this->db->maintainAfterCommit();
                    return $result;
                }
                throw new StorageError('Queued write exceeds 2 MiB limit');
            }
            if (
                $this->db->groupCommit
                    && $this->db->commits instanceof GroupCommitStore
                    && $this->db->engine instanceof BinaryLsm
            ) {
                $request = $this->requestWithin(2097152);
                if ($request !== null) {
                    $result = $this->db->commits->groupPublish($request, $this->db->planGroup(...));
                    $this->db->maintainAfterCommit();
                    return $result;
                }
                // Large requests keep the original individual commit path.
            }
            $prepared = $this->db->engine instanceof PreparedEngine ? $this->db->engine->prepare($this->writes) : null;
            $build = function (?string $head) use ($prepared): string {
                $state = $head === $this->snapshot ? $this->baseState : $this->db->state($head);
                if ($head !== $this->snapshot) {
                    if ($this->scanned) throw new Conflict('Scan snapshot changed');
                    foreach ($this->ranges as [$lo, $hi])
                        if (!$this->db->sameRange($this->baseState, $state, $lo, $hi))
                            throw new Conflict('Range changed');
                    foreach ($this->reads as $k => $v)
                        if ($this->db->engine->get($state, substr($k, 2)) !== $v)
                            throw new Conflict('Read/write conflict: ' . $k);
                }
                $next = $prepared !== null
                    ? $this->db->engine->attach($state, $prepared)
                    : $this->db->engine->apply($state, $this->writes);
                return $this->db->manifest($head, $next, $this->id);
            };
            if ($prepared !== null && $this->db->commits instanceof CoordinatedCommitStore) {
                $result = $this->db->commits->publish($build);
                $this->db->maintainAfterCommit();
                return $result;
            }
            for ($i = 0; $i <= $maxRetries; $i++) {
                $head = $this->db->commits->head();
                $manifest = $build($head);
                if ($this->db->commits->compareAndSwap($head, $manifest)) {
                    $this->db->maintainAfterCommit();
                    return $manifest;
                }
                $this->casRetries++;
                $this->db->clock->sleepMicros(min(2000, 50 * ($i + 1)));
            }
            throw new Conflict('CAS retry budget exhausted');
        } catch (UnknownCommit $e) {
            $outcome = 'unknown_commits';
            $e->transactionId = $this->id;
            throw $e;
        } catch (Conflict $e) {
            $outcome = 'conflicts';
            throw $e;
        } catch (\Throwable $e) {
            $outcome = 'commit_errors';
            throw $e;
        } finally {
            $this->db->transactionMetrics[$outcome]++;
            $this->db->transactionMetrics['cas_retries'] += $this->casRetries;
            $this->db->transactionMetrics['commit_ns'] += hrtime(true) - $started;
            $this->closed = true;
            $this->releaseProtection();
        }
    }
}
