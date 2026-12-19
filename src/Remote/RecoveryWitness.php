<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original offline disaster-recovery evidence. No write or online anti-rollback primitive.
require_once __DIR__ . '/../Integrity.php';
require_once __DIR__ . '/S3Store.php';

final class RecoveryWitness {
    public const MAX_MANIFESTS = 10000;

    private static function store(Database $db, bool $externallyQuiesced): S3Store {
        if (!$externallyQuiesced)
            throw new StorageError('External exclusion of ALL clients and in-flight requests required');
        $s = $db->objects;
        if (
            !$s instanceof S3Store || $db->commits !== $s || !$db->engine instanceof BinaryLsm
        )
            throw new StorageError('Requires a single v6-v9 binary S3 backend');
        $s->gcScope();
        return $s;
    }

    private static function idle(array $c): void {
        if ($c['head'] === null
            || $c['owner'] !== null
            || $c['gc_barrier'] !== null
            || ($c['gc_intent'] ?? null) !== null
            || $c['writers']
            || $c['readers']
            || $c['queue']
            || $c['receipts'])
            throw new Conflict('Witness requires nonempty fully drained control');
    }

    private static function summary(S3Store $s, array $c): array {
        return [
            'format' => 'grugletdb-recovery-witness-v1',
            'scope' => $s->gcScope(),
            'control_format' => $c['format'],
            'control_sha256' => Codec::id(Codec::encode($c)),
            'head' => $c['head'],
            'epoch' => $c['epoch'],
            'object_generation' => $c['object_generation'] ?? null,
            'checkpoints' => count($c['pins'])
        ];
    }

    private static function inspect(Database $db, S3Store $s, array $c, int $limit): array {
        if ($limit < 1 || $limit > self::MAX_MANIFESTS) throw new StorageError('Invalid witness history limit');
        return $s->withFreshReads(function () use ($db, $s, $c, $limit) {
            // Include every retained ancestor and any checkpoint branch. Do not silently truncate.
            $roots = [$c['head'], ...array_column($c['pins'], 'manifest_id')];
            $seen = [];
            foreach ($roots as $root) {
                $id = $root;
                $path = [];
                while ($id !== null) {
                    if (isset($path[$id])) throw new StorageError('Witness history cycle');
                    if (isset($seen[$id])) break;
                    if (count($seen) >= $limit) throw new StorageError('Witness history limit exceeded');
                    $path[$id] = true;
                    $m = $db->metadata->read($id, 'lsm-binary', true);
                    Integrity::check($db, true, $id);
                    $seen[$id] = true;
                    $id = $m['parent'];
                }
            }
            if ($s->control() !== $c) throw new Conflict('Control changed during witness inspection');
            return self::summary($s, $c) + ['manifests' => count($seen)];
        });
    }

    /** Capture only from a trusted externally frozen source; keep bytes/digest outside its failure domain. */
    public static function capture(Database $db, bool $externallyQuiesced, int $limit = self::MAX_MANIFESTS): array {
        $s = self::store($db, $externallyQuiesced);
        $c = $s->control();
        self::idle($c);
        return self::inspect($db, $s, $c, $limit);
    }

    /** Verify exact frozen state, not a monotonic online witness; any change requires investigation. */
    public static function verify(
        Database $db,
        array $witness,
        string $approvedDigest,
        bool $externallyQuiesced,
        int $limit = self::MAX_MANIFESTS
    ): array {
        Codec::checkId($approvedDigest);
        if (!hash_equals($approvedDigest, Codec::id(Codec::encode($witness))))
            throw new StorageError('Witness approval mismatch');
        if (
            count($witness) !== 9
                || ($witness['format'] ?? null) !== 'grugletdb-recovery-witness-v1'
                || !is_int($witness['manifests'] ?? null)
                || $witness['manifests'] < 1
                || $witness['manifests'] > self::MAX_MANIFESTS
        )
            throw new StorageError('Invalid recovery witness');
        $s = self::store($db, $externallyQuiesced);
        $c = $s->control();
        self::idle($c);
        $expected = self::summary($s, $c) + ['manifests' => $witness['manifests']];
        if ($expected !== $witness)
            throw new Conflict('Frozen control differs from approved witness; investigate rollback or other changes');
        if (self::inspect($db, $s, $c, $limit) !== $witness)
            throw new Conflict('Frozen history differs from approved witness');
        return [
            'status' => 'exact_frozen_state_verified',
            'manifests' => $witness['manifests'],
            'retry_authorized' => false,
            'cutover_authorized' => false,
            'external_exclusion_verified' => false,
            'online_rollback_protection' => false
        ];
    }
}
