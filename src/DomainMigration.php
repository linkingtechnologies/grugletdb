<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/Integrity.php';

// SPDX-License-Identifier: LGPL-3.0-only
// Original implementation, using snapshot protection and immutable descriptors.
final class DomainMigration {
    /** Copy one snapshot to a fresh domain. No history, pins or queue entries are transferred.
     * Destination is exclusively reserved for migration by the operator until success.
     */
    public static function copy(
        Database $source,
        LocalStore $destination,
        ?string $snapshot = null,
        bool $sql = true
    ): array {
        return $source->objects instanceof FreshReadStore
            ? $source->objects->withFreshReads(fn () => self::copyFresh($source, $destination, $snapshot, $sql))
            : self::copyFresh($source, $destination, $snapshot, $sql);
    }

    private static function copyFresh(Database $source, LocalStore $destination, ?string $snapshot, bool $sql): array {
        if ($source->objects instanceof S3Store)
            throw new StorageError('v8 migration not qualified');
        if (
            !$source->engine instanceof BinaryLsm
                || $source->objects !== $source->commits
                || !($source->objects instanceof MaintenanceStore || $source->objects instanceof AppendOnlyStore)
                || !$source->objects instanceof ObjectIdentityStore
        )
            throw new StorageError('Migration requires protected binary source');
        if ($destination->identityDomain() === 'plain-sha256')
            throw new StorageError('Migration destination must be encrypted');
        if ($source->objects->identityDomain() === $destination->identityDomain())
            throw new StorageError('Migration requires a different identity domain');
        $start = hrtime(true);
        $lease = $source->protect();
        $destLease = null;
        try {
            $destLease = $destination->protect();
            if ($destination->head() !== null) throw new StorageError('Migration destination must not have a HEAD');
            $head = $source->commits->head();
            if ($head === null) throw new StorageError('Empty source');
            $snapshot ??= $head;
            // Explicit snapshot must be reachable from the captured committed HEAD.
            // Refuse an orphan staged manifest or a pruned ancestry rather than guessing.
            Codec::checkId($snapshot);
            $cursor = $head;
            $seen = [];
            while ($cursor !== $snapshot) {
                if ($cursor === null || isset($seen[$cursor]))
                    throw new StorageError('Snapshot is not in committed source history');
                $seen[$cursor] = true;
                $cursor = $source->metadata->read($cursor, 'lsm-binary', true)['parent'];
            }

            $before = Integrity::check($source, $sql, $snapshot);
            $state = $source->state($snapshot, true);
            $ids = [];
            $bytes = 0;
            foreach ($state['runs'] as &$run) {
                unset($run['_ref']);
                foreach ($run['blocks'] as &$block) {
                    $old = $block['id'];
                    if (!isset($ids[$old])) {
                        $raw = $source->objects->get($old);
                        $id = $destination->put($raw);
                        if ($destination->get($id) !== $raw)
                            throw new StorageError('Migration block verification failed');
                        $ids[$old] = $id;
                        $bytes += strlen($raw);
                    }
                    $block['id'] = $ids[$old];
                }
                unset($block);
            }
            unset($run);
            $target = openDatabase('lsm-o1', $destination, 0);
            // A new history root: no invalid parent IDs or transaction outcomes from the old domain.
            $next = $target->manifest(null, $state, null);
            $after = Integrity::check($target, $sql, $next);
            // Compare all visible keys, including catalog, indexes, counters and arbitrary binary values.
            $a = $source->engine->rows($source->state($snapshot, true));
            $b = $target->engine->rows($target->state($next, true));
            $count = 0;
            while ($a->valid() && $b->valid()) {
                if ((string) $a->key() !== (string) $b->key() || $a->current() !== $b->current())
                    throw new StorageError('Migration logical mismatch');
                $count++;
                $a->next();
                $b->next();
            }
            if ($a->valid() || $b->valid()) throw new StorageError('Migration row count mismatch');
            if (!$destination->compareAndSwap(null, $next))
                throw new Conflict('Migration destination was published concurrently');
            return [
                'source_snapshot' => $snapshot,
                'destination_snapshot' => $next,
                'blocks_copied' => count($ids),
                'block_payload_bytes' => $bytes,
                'visible_keys_verified' => $count,
                'source_integrity' => $before,
                'destination_integrity' => $after,
                'elapsed_ms' => (hrtime(true) - $start) / 1e6
            ];
        } finally {
            $destLease?->release();
            $lease?->release();
        }
    }
}

// Legacy PHP type names; native declarations above are authoritative.
