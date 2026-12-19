<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/../Storage.php';
require_once __DIR__ . '/../Checkpoints.php';
require_once __DIR__ . '/DistributedQueue.php';

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original control protocol; SlateDB FenceableManifest epoch check adapted below.
final class DistributedControl {
    public static function initial(): array {
        return [
            'format' => 'grugletdb-control-v6',
            'revision' => bin2hex(random_bytes(16)),
            'head' => null,
            'epoch' => 0,
            'owner' => null,
            'pins' => [],
            'queue' => [],
            'receipts' => [],
            'readers' => [],
            'writers' => [],
            'gc_barrier' => null,
            'object_generation' => 1,
            'gc_intent' => null
        ];
    }

    public static function checkToken(string $token): void {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $token)) throw new StorageError('Invalid control token');
    }

    public static function checkName(string $name): void {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $name)) throw new StorageError('Invalid checkpoint name');
    }

    public static function decode(string $bytes): array {
        if (strlen($bytes) > 65536) throw new StorageError('Oversized control record');
        $c = Codec::decode($bytes);
        if (
            count($c) !== 13
                || ($c['format'] ?? null) !== 'grugletdb-control-v6'
                || !is_string($c['revision'] ?? null)
                || !is_int($c['epoch'] ?? null)
                || $c['epoch'] < 0
                || !array_key_exists('head', $c)
                || !array_key_exists('owner', $c)
                || !is_array($c['pins'] ?? null)
                || count($c['pins']) > 128
        )
            throw new StorageError('Invalid control record');
        self::checkToken($c['revision']);
        if ($c['head'] !== null) {
            if (!is_string($c['head'])) throw new StorageError('Invalid control head');
            Codec::checkId($c['head']);
        }
        if ($c['owner'] !== null) {
            if (!is_string($c['owner']) || $c['epoch'] === 0) throw new StorageError('Invalid owner');
            self::checkToken($c['owner']);
        }
        foreach ($c['pins'] as $name => $pin) {
            if (
                !is_string($name)
                    || !str_starts_with($name, 'cp:')
                    || !is_array($pin)
                    || count($pin) !== 2
                    || !is_string($pin['manifest_id'] ?? null)
                    || !is_int($pin['created_us'] ?? null)
                    || $pin['created_us'] <= 0
            )
                throw new StorageError('Invalid checkpoint');
            self::checkName(substr($name, 3));
            Codec::checkId($pin['manifest_id']);
        }
        DistributedQueue::validate($c);
        if (!is_array($c['writers'] ?? null) || count($c['writers']) > 32 || !array_key_exists('gc_barrier', $c))
            throw new StorageError('Invalid writer admission state');
        foreach ($c['writers'] as $k => $v) {
            if (!is_string($k) || !str_starts_with($k, 'w:') || $v !== true)
                throw new StorageError('Invalid writer registration');
            self::checkToken(substr($k, 2));
        }
        if ($c['gc_barrier'] !== null) {
            if (!is_string($c['gc_barrier'])) throw new StorageError('Invalid GC barrier');
            self::checkToken($c['gc_barrier']);
            if ($c['owner'] !== $c['gc_barrier'] || $c['writers'] || $c['readers'] || $c['queue'] || $c['receipts'])
                throw new StorageError('GC barrier not exclusive');
        }
        $gen = $c['object_generation'] ?? null;
        if (!is_int($gen) || $gen < 1 || !array_key_exists('gc_intent', $c))
            throw new StorageError('Invalid object generation');
        $refs = [$c['head']];
        foreach ($c['pins'] as $p) $refs[] = $p['manifest_id'];
        foreach ($c['readers'] as $p) $refs[] = $p['snapshot'];
        foreach ($c['queue'] as $p) {
            $refs[] = $p['object'];
            $refs[] = $p['snapshot'];
        }
        foreach ($c['receipts'] as $p) {
            $refs[] = $p['object'];
            $refs[] = $p['head'];
        }
        foreach ($refs as $id)
            if ($id !== null && strcmp(self::objectGeneration($id), sprintf('%016x', $gen)) > 0)
                throw new StorageError('Future object generation in control');
        if ($c['gc_intent'] !== null) {
            $in = $c['gc_intent'];
            if (
                $c['gc_barrier'] !== null
                    || !is_array($in)
                    || count($in) !== 4
                    || !is_string($in['digest'] ?? null)
                    || !is_array($in['targets'] ?? null)
                    || !$in['targets']
                    || count($in['targets']) > self::MAX_GC_TARGETS
            )
                throw new StorageError('Invalid generation GC intent');
            if (
                !is_int($in['epoch'] ?? null)
                    || $in['epoch'] < 1
                    || $in['epoch'] > $c['epoch']
                    || !is_string($in['token'] ?? null)
            )
                throw new StorageError('Invalid online GC identity');
            self::checkToken($in['token']);
            Codec::checkId($in['digest']);
            foreach ($in['targets'] as $id => $tag) {
                if (
                    !is_string($id)
                        || strcmp(self::objectGeneration($id), sprintf('%016x', $gen)) >= 0
                        || !is_string($tag)
                        || strlen($tag) > 128
                        || !preg_match('/\A"[\x21\x23-\x7e]+"\z/D', $tag)
                )
                    throw new StorageError('Invalid generation GC target');
            }
            foreach ($refs as $id)
                if ($id !== null && isset($in['targets'][$id]))
                    throw new StorageError('GC target is a control root');
        }
        return $c;
    }

    public const MAX_GC_TARGETS = 128; // bound the active intent, not lifetime deletions

    public static function objectGeneration(string $id): string {
        Codec::checkId($id);
        $g = substr($id, 0, 16);
        if ($g === '0000000000000000' || strcmp($g, '7fffffffffffffff') > 0)
            throw new StorageError('Invalid physical object generation');
        return $g;
    }

    public static function assertOwner(array $c, int $epoch, string $token): void {
        self::checkToken($token);
        // Selective adaptation of SlateDB FenceableTransactionalObject::check_epoch
        // (slatedb-txn-obj/src/lib.rs, Apache-2.0). Lower stored epoch is
        // also rejected (possible rollback), not a process panic.
        if ($epoch < $c['epoch']) throw new Conflict('Writer fenced out');
        if ($epoch > $c['epoch']) throw new StorageError('Stored epoch lower than claimed epoch');
        if ($c['owner'] !== $token) throw new Conflict('Writer token revoked');
    }
}

/** Publication or release response was ambiguous. Reconcile all IDs via Database::committed(). */
final class UnknownBatchCommit extends UnknownCommit {
    public function __construct(public readonly array $transactionIds, UnknownCommit $cause) {
        parent::__construct('Batch outcome unknown; inspect transaction IDs and fence state', 0, $cause);
    }
}

// Legacy PHP type names; native declarations above are authoritative.
