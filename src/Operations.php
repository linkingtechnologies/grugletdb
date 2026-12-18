<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB operational interface; no donor code copied.
require_once __DIR__ . '/Integrity.php';

final class Operations {
    public const SCHEMA = 1;
    private const COUNTERS = [
        'transaction' => [
            'opened', 'read_only_commits', 'write_commits', 'conflicts', 'unknown_commits', 'commit_errors',
            'rollbacks', 'cas_retries', 'commit_ns'
        ],
        'compaction' => [
            'published',
            'input_runs',
            'input_records',
            'output_records',
            'max_input_records',
            'planned_input_bytes',
            'max_planned_input_bytes',
            'byte_budget_exceeded'
        ],
        'validation' => ['range_fast', 'range_compare', 'group_base_hits'],
        'metadata' => ['descriptor_reads', 'descriptor_hits', 'descriptor_puts'],
        'engine' => [
            'block_reads', 'cache_hits', 'bloom_skips', 'offset_hits', 'offset_builds', 'slice_hits', 'slice_builds',
            'range_seeks', 'cache_evictions'
        ],
        'sync' => ['file_syncs', 'directory_syncs'],
        'group' => [
            'groups_published', 'transactions_published', 'groups_resolved', 'direct_groups', 'queued_requests',
            'collection_windows', 'requested_wait_us', 'collected_requests', 'collected_bytes', 'max_collected_requests'
        ],
        'key_lock' => ['sets', 'stripes', 'wait_ns'],
        'control_contention' => [
            'cas_attempts',
            'cas_success',
            'cas_rejected',
            'admission_waits',
            'pin_batch_cas',
            'pins_released',
            'pin_cleanup_failures',
            'head_reads',
            'reader_sleeps',
            'reader_wait_us',
            'writer_sleeps',
            'writer_wait_us',
            'enqueue_sleeps',
            'enqueue_wait_us',
            'commit_sleeps',
            'commit_wait_us',
            'collection_sleeps',
            'collection_wait_us',
            'commit_busy_observations',
            'collection_windows',
            'admission_reads_saved',
            'gc_guard_reads_saved',
            'publication_duplicate_gets_saved',
            'publication_validation_objects',
            'drain_batches',
            'drain_transactions',
            'drain_batches_ge2',
            'drain_batches_ge4',
            'drain_election_races',
            'leader_deferrals',
            'leader_sleeps',
            'leader_wait_us',
            'leader_fallbacks',
            'leader_preferred_attempts'
        ],
        'receipt_cleanup' => [
            'attempts', 'owner_waits', 'cas_rejected', 'uncertain_updates', 'observed', 'confirmed_absent', 'failures',
            'overflow'
        ],
    ];

    /** Instance counters only. No user-controlled labels, paths, IDs, SQL or exception strings. */
    public static function metrics(Database $db): array {
        $raw = [
            'transaction' => $db->transactionMetrics,
            'compaction' => $db->compactionMetrics,
            'validation' => $db->validationMetrics,
            'metadata' => $db->metadata->metrics
        ];
        if ($db->engine instanceof BinaryLsm) $raw['engine'] = $db->engine->metrics;
        if ($db->objects instanceof LocalStore) {
            $raw['sync'] = $db->objects->syncMetrics;
            $raw['group'] = $db->objects->groupMetrics;
            $raw['key_lock'] = $db->objects->keyLockMetrics;
        }
        if ($db->objects instanceof S3Store) {
            $raw['receipt_cleanup'] = $db->objects->receiptCleanupStatus();
            $raw['control_contention'] = $db->objects->controlContentionStatus();
        }
        $c = [];
        foreach ($raw as $group => $values)
            foreach (self::COUNTERS[$group] as $name) {
                $v = $values[$name] ?? null;
                if (is_int($v) && $v >= 0) $c[$group][$name] = $v;
            }
        $gauges = ['maintenance_error' => $db->maintenanceError !== null ? 1 : 0];
        if (isset($raw['receipt_cleanup'])) $gauges['receipt_cleanup_deferred'] = $raw['receipt_cleanup']['deferred'];
        if (isset($raw['control_contention'])) {
            foreach (['deferred_readers', 'deferred_writers'] as $name)
                $gauges['control_contention_' . $name] = $raw['control_contention'][$name];
        }
        if ($db->engine instanceof BinaryLsm) {
            $gauges['cache_bytes'] = $db->engine->cacheBytes();
            $gauges['cache_entries'] = $db->engine->cacheEntries();
        }
        return ['schema' => self::SCHEMA, 'scope' => 'instance', 'counters' => $c, 'gauges' => $gauges];
    }

    public static function prometheus(Database $db): string {
        $r = self::metrics($db);
        $out = [];
        foreach ($r['counters'] as $g => $values)
            foreach ($values as $k => $v) {
                $gauge = str_starts_with($k, 'max_');
                $n = 'grugletdb_' . $g . '_' . $k . ($gauge ? '' : '_total');
                $out[] = '# TYPE ' . $n . ' ' . ($gauge ? 'gauge' : 'counter');
                $out[] = $n . ' ' . $v;
            }
        foreach ($r['gauges'] as $k => $v) {
            $n = 'grugletdb_' . $k;
            $out[] = '# TYPE ' . $n . ' gauge';
            $out[] = $n . ' ' . $v;
        }
        return implode("\n", $out) . "\n";
    }

    /** Stable redacted report. A successful metadata probe is not a full data or writeability check. */
    public static function inspect(LocalStore $store, string $level = 'health', int $limit = 100000): array {
        if (!in_array($level, ['health', 'inspect', 'quick', 'verify'], true))
            throw new \InvalidArgumentException('Inspection level');
        if ($limit < 1 || $limit > 1000000) throw new \InvalidArgumentException('Inventory limit');
        $start = hrtime(true);
        $lease = $store->tryProtect() ?? throw new StorageBusy('Maintenance busy');
        try {
            $head = $store->head();
            $r = [
                'schema' => self::SCHEMA,
                'scope' => 'local_store',
                'level' => $level,
                'status' => $head === null ? 'empty' : 'ok',
                'initialized' => $head !== null,
                'encrypted' => $store->identityDomain() !== 'plain-sha256',
                'initialization_marker_present' => $store->hasInitializationMarker()
            ];
            if ($head !== null && !$r['initialization_marker_present']) {
                $r['status'] = 'degraded';
                $r['reason'] = 'initialization_marker_missing';
            }
            if ($head !== null) {
                $m = Codec::decode($store->get($head));
                $engine = $m['engine'] ?? null;
                if ($engine !== 'lsm-binary')
                    throw new StorageError('Unsupported manifest engine');
                $db = openDatabase(($m['format'] ?? null) === 4 ? 'lsm-o1' : $engine, $store, 0);
                $state = $db->state($head, true);
                $r['engine'] = $engine;
                $r['manifest_format'] = $m['format'];
                $r['runs'] = isset($state['runs']) ? count($state['runs']) : null;
                if ($level === 'quick' || $level === 'verify') {
                    if (!$db->engine instanceof BinaryLsm)
                        throw new \LogicException('Integrity requires binary engine');
                    $i = Integrity::check($db, $level === 'verify', $head);
                    // Exclude snapshot IDs, names, raw messages; return explicit counts only.
                    $r['integrity'] = [
                        'sql_checked' => $i['sql_checked'],
                        'visible_keys' => $i['visible_keys'],
                        'tables' => $i['tables'],
                        'rows' => $i['rows'],
                        'indexes' => $i['indexes'],
                        'index_entries' => $i['index_entries'],
                        'unique_guards' => $i['unique_guards']
                    ];
                }
            }
            if ($level === 'inspect') {
                $r['inventory'] = $store->operationalInventory($limit);
                $r['checkpoint_count'] = count($store->checkpoints());
            }
            $r['elapsed_ms'] = (hrtime(true) - $start) / 1e6;
            return $r;
        } finally {
            $lease->release();
        }
    }

    /** Explicit durable reconciliation, never resubmits; absence is not proof of abort. */
    public static function transactionStatus(LocalStore $store, string $id, int $limit = 100000): array {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id) || $limit < 1 || $limit > 1000000)
            throw new \InvalidArgumentException('Transaction lookup arguments');
        $lease = $store->tryProtect() ?? throw new StorageBusy('Maintenance busy');
        $n = 0;
        $status = 'unknown';
        $reason = 'history_unavailable';
        try {
            try {
                $head = $store->durableHead();
                $seen = [];
                while ($head !== null && $n < $limit) {
                    if (isset($seen[$head])) throw new StorageError('Manifest cycle');
                    $seen[$head] = true;
                    $m = Codec::decode($store->get($head));
                    $n++;
                    if (
                        !in_array($m['format'] ?? null, [1, 2, 3, 4], true)
                            || !array_key_exists('parent', $m)
                            || !is_array($m['state'] ?? null)
                    )
                        throw new StorageError('Invalid history');
                    $tx = $m['tx'] ?? null;
                    $txs = $m['txs'] ?? [];
                    if (
                        ($tx !== null && (!is_string($tx) || !preg_match('/\A[0-9a-f]{32}\z/D', $tx)))
                            || !is_array($txs)
                            || !array_is_list($txs)
                    )
                        throw new StorageError('Invalid transaction metadata');
                    foreach ($txs as $t)
                        if (!is_string($t) || !preg_match('/\A[0-9a-f]{32}\z/D', $t))
                            throw new StorageError('Invalid transaction metadata');
                    $parent = $m['parent'];
                    if ($parent !== null) {
                        if (!is_string($parent)) throw new StorageError('Invalid parent');
                        Codec::checkId($parent);
                    }
                    if ($tx === $id || in_array($id, $txs, true)) {
                        $status = 'committed';
                        $reason = 'durable_history_match';
                        break;
                    }
                    $head = $parent;
                }
                if ($status !== 'committed') {
                    if ($head === null) {
                        $status = 'not_found';
                        $reason = 'not_in_available_history';
                    } else $reason = 'scan_limit';
                }
            } catch (StorageBusy $e) {
                throw $e;
            } catch (StorageError $e) {
                $status = 'unknown';
                $reason = 'history_or_barrier_unavailable';
            }
            return [
                'schema' => self::SCHEMA,
                'scope' => 'local_store',
                'status' => $status,
                'reason' => $reason,
                'manifests_examined' => $n,
                'safe_to_retry' => false
            ];
        } finally {
            $lease->release();
        }
    }
}

// Legacy PHP type names; native declarations above are authoritative.
