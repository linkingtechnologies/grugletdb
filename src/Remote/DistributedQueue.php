<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original queue protocol. Resource budget predicate adapted from SlateDB
// ResourceLimiterInner::can_allocate (Apache-2.0, see reference/slatedb).
final class DistributedQueue {
    public const MAX_PENDING = 64, MAX_RECEIPTS = 128, MAX_BYTES = 2097152, MAX_READERS = 64;

    public static function fits(int $used, int $additional, int $limit): bool {
        // Rust checked_add(...).is_some_and(|new_usage| new_usage <= limit),
        // translated to subtraction to avoid PHP integer overflow.
        return $used >= 0 && $additional >= 0 && $used <= $limit && $additional <= $limit - $used;
    }

    public static function request(array $r): void {
        if (
            count($r) !== 6
                || !is_string($r['id'] ?? null)
                || !array_key_exists('snapshot', $r)
                || !is_bool($r['scanned'] ?? null)
        )
            throw new StorageError('Invalid queue request');
        DistributedControl::checkToken($r['id']);
        self::snapshot($r['snapshot']);
        $reads = [];
        foreach (['reads', 'writes', 'ranges'] as $name) {
            if (!is_array($r[$name] ?? null) || !array_is_list($r[$name]))
                throw new StorageError('Invalid queue request list');
            $seen = [];
            foreach ($r[$name] as $pair) {
                if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2)
                    throw new StorageError('Invalid request pair');
                [$a, $b] = $pair;
                if ($name === 'ranges') {
                    self::b64($a, true);
                    self::b64($b, true);
                    continue;
                }
                $key = self::b64($a, false);
                self::b64($b, true);
                $key = 'k:' . $key;
                if (isset($seen[$key])) throw new StorageError('Duplicate request key');
                $seen[$key] = true;
                if ($name === 'writes' && !isset($reads[$key])) throw new StorageError('Write missing read validation');
            }
            if ($name === 'reads') $reads = $seen;
            if ($name === 'writes' && !$seen) throw new StorageError('Empty write request');
        }
        if (strlen(Codec::encode($r)) > self::MAX_BYTES) throw new StorageError('Oversized queue request');
    }

    private static function b64(mixed $v, bool $nullable): ?string {
        if ($nullable && $v === null) return null;
        if (!is_string($v) || ($decoded = base64_decode($v, true)) === false || base64_encode($decoded) !== $v)
            throw new StorageError('Invalid request encoding');
        return $decoded;
    }

    public static function snapshot(mixed $s): void {
        if ($s !== null) {
            if (!is_string($s)) throw new StorageError('Invalid snapshot');
            Codec::checkId($s);
        }
    }

    public static function validate(array $c): void {
        foreach (['queue', 'receipts', 'readers'] as $n)
            if (!is_array($c[$n] ?? null)) throw new StorageError('Invalid coordination queue');
        if (
            count($c['queue']) > self::MAX_PENDING
                || count($c['queue']) + count($c['receipts']) > self::MAX_RECEIPTS
                || count($c['readers']) > self::MAX_READERS
        )
            throw new StorageError('Control capacity exceeded');
        $bytes = 0;
        foreach ($c['queue'] as $id => $p) {
            self::key($id);
            if (
                !is_array($p)
                    || count($p) !== 3
                    || !is_string($p['object'] ?? null)
                    || !is_int($p['bytes'] ?? null)
                    || $p['bytes'] < 1
                    || !array_key_exists('snapshot', $p)
                    || isset($c['receipts'][$id])
            )
                throw new StorageError('Invalid pending request');
            Codec::checkId($p['object']);
            self::snapshot($p['snapshot']);
            if (!self::fits($bytes, $p['bytes'], self::MAX_BYTES)) throw new StorageError('Queue bytes exceeded');
            $bytes += $p['bytes'];
        }
        foreach ($c['receipts'] as $id => $p) {
            self::key($id);
            if (
                !is_array($p)
                    || count($p) !== 3
                    || !is_string($p['object'] ?? null)
                    || !in_array($p['status'] ?? null, ['ok', 'conflict'], true)
                    || !array_key_exists('head', $p)
            )
                throw new StorageError('Invalid receipt');
            Codec::checkId($p['object']);
            self::snapshot($p['head']);
            if (($p['status'] === 'ok') !== ($p['head'] !== null)) throw new StorageError('Invalid receipt head');
        }
        foreach ($c['readers'] as $id => $p) {
            self::key($id);
            if (!is_array($p) || count($p) !== 1 || !array_key_exists('snapshot', $p))
                throw new StorageError('Invalid reader pin');
            self::snapshot($p['snapshot']);
        }
    }

    private static function key(mixed $id): void {
        if (!is_string($id) || !str_starts_with($id, 't:')) throw new StorageError('Invalid queue key');
        DistributedControl::checkToken(substr($id, 2));
    }
}

// Legacy PHP type names; native declarations above are authoritative.
