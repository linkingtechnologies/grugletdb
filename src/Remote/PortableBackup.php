<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original portable archive implementation; typed remapping, never textual hash substitution.
require_once __DIR__ . '/../Integrity.php';
require_once __DIR__ . '/S3Store.php';

final class PortableBackup {
    public const MAX_MANIFESTS = 10000;

    public function __construct(private LocalStore $archive) {}

    private static function security(ObjectIdentityStore $from, ObjectIdentityStore $to): void {
        if ($from->identityDomain() !== 'plain-sha256' && $to->identityDomain() === 'plain-sha256')
            throw new StorageError('Encrypted source requires encrypted destination');
    }

    private static function chain(Database $db, string $head): array {
        $ids = [];
        $seen = [];
        while ($head !== null) {
            if (isset($seen[$head]) || count($ids) >= self::MAX_MANIFESTS)
                throw new StorageError('History cycle or scan limit');
            $seen[$head] = true;
            $ids[] = $head;
            $head = $db->metadata->read($head, 'lsm-binary', true)['parent'];
        }
        return $ids;
    }

    private static function pins(array $pins, array $map): array {
        if (count($pins) > 128) throw new StorageError('Checkpoint limit');
        foreach ($pins as $name => &$pin) {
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
            DistributedControl::checkName(substr($name, 3));
            $pin['manifest_id'] = $map[$pin['manifest_id']]
                ?? throw new StorageError('Checkpoint outside retained history');
        }
        unset($pin);
        return $pins;
    }

    /** Copy block payloads unchanged, rewrite only typed references in descriptors/manifests. */
    private static function remap(
        Database $src,
        Database $dst,
        array $newestFirst,
        bool $truncated,
        callable $emit
    ): array {
        $blocks = [];
        $descriptors = [];
        $map = [];
        $parent = null;
        $bytes = 0;
        $rewriteRun = function (array $run) use ($src, &$blocks, &$bytes, $emit): array {
            foreach ($run['blocks'] as &$b) {
                $old = $b['id'];
                if (!isset($blocks[$old])) {
                    $raw = $src->objects->get($old);
                    $blocks[$old] = $emit($raw);
                    $bytes += strlen($raw);
                }
                $b['id'] = $blocks[$old];
            }
            unset($b);
            return $run;
        };
        $rewriteRef = function (string $old) use ($src, &$descriptors, $rewriteRun, $emit): string {
            if (!isset($descriptors[$old])) {
                $raw = Codec::decode($src->objects->get($old));
                $raw['run'] = $rewriteRun($raw['run']);
                $descriptors[$old] = $emit(Codec::encode($raw));
            }
            return $descriptors[$old];
        };
        foreach (array_reverse($newestFirst) as $old) {
            Integrity::check($src, true, $old);
            $m = Codec::decode($src->objects->get($old));
            if (($m['format'] ?? null) !== ManifestMetadata::FORMAT) throw new StorageError('Unsupported manifest');
            foreach ($m['state']['run_refs'] as &$r) $r = $rewriteRef($r);
            unset($r);
            $m['parent'] = $parent;
            unset($m['history_truncated']);
            if ($parent === null && $truncated) $m['history_truncated'] = true;
            $new = $emit(Codec::encode($m));
            Integrity::check($dst, true, $new);
            $a = $src->engine->rows($src->state($old, true));
            $b = $dst->engine->rows($dst->state($new, true));
            while ($a->valid() && $b->valid()) {
                if ((string) $a->key() !== (string) $b->key() || $a->current() !== $b->current())
                    throw new StorageError('Logical snapshot mismatch');
                $a->next();
                $b->next();
            }
            if ($a->valid() || $b->valid()) throw new StorageError('Snapshot row count mismatch');
            $map[$old] = $new;
            $parent = $new;
        }
        return [
            'head' => $parent,
            'map' => $map,
            'blocks' => count($blocks),
            'descriptors' => count($descriptors),
            'block_bytes' => $bytes
        ];
    }

    private static function emit(ObjectStore $dest, string $raw): string {
        $id = $dest->put($raw);
        if ($dest->get($id) !== $raw) throw new StorageError('Copied object mismatch');
        return $id;
    }

    /** Source barrier is operator-owned and is never released by this class. */
    public function capture(Database $db, int $epoch, string $token, ?int $retain = null): array {
        $s = $db->objects;
        if (
            !$s instanceof S3Store || $db->commits !== $s || !$db->engine instanceof BinaryLsm
        )
            throw new StorageError('Requires v8/v9 binary source');
        self::security($s, $this->archive);
        if ($retain !== null && ($retain < 1 || $retain > self::MAX_MANIFESTS))
            throw new StorageError('Invalid retention count');
        $lease = $this->archive->protect();
        try {
            if ($this->archive->head() !== null) throw new Conflict('Archive already published');
            return $s->withFreshReads(function () use ($db, $s, $epoch, $token, $retain) {
                $c = $s->recoverableGcControl($epoch, $token);
                if ($c['gc_intent'] !== null || $c['head'] === null)
                    throw new StorageError('Source must be nonempty and have no active GC intent');
                $all = self::chain($db, $c['head']);
                $n = $retain === null ? count($all) : min($retain, count($all));
                foreach ($c['pins'] as $pin) {
                    $i = array_search($pin['manifest_id'], $all, true);
                    if ($i === false) throw new StorageError('Checkpoint outside history');
                    $n = max($n, $i + 1);
                }
                $keep = array_slice($all, 0, $n);
                $root = Codec::decode($s->get(end($keep)));
                $truncated = $n < count($all) || isset($root['history_truncated']);
                $dst = openDatabase('lsm-o1', $this->archive, 0);
                $copy = self::remap($db, $dst, $keep, $truncated, fn ($raw) => self::emit($this->archive, $raw));
                $catalog = [
                    'format' => 'grugletdb-portable-archive-v1',
                    'source_protocol' => 9,
                    'source_head' => $c['head'],
                    'head' => $copy['head'],
                    'snapshots' => $copy['map'],
                    'pins' => self::pins($c['pins'], $copy['map']),
                    'history_truncated' => $truncated,
                    'omitted' => count($all) - $n
                ];
                $id = self::emit($this->archive, Codec::encode($catalog));
                $this->validate($id);
                $s->recoverableGcControl($epoch, $token, $c['revision']);
                if (!$this->archive->compareAndSwap(null, $id)) throw new Conflict('Archive publication raced');
                return ['catalog' => $id, 'snapshots' => count($keep), 'source_barrier_retained' => true] + $copy;
            });
        } finally {
            $lease->release();
        }
    }

    private function validate(string $id): array {
        $c = Codec::decode($this->archive->get($id));
        if (
            ($c['format'] ?? null) !== 'grugletdb-portable-archive-v1'
                || !in_array($c['source_protocol'] ?? null, [8, 9], true)
                || !is_string($c['head'] ?? null)
                || !is_string($c['source_head'] ?? null)
                || !is_array($c['snapshots'] ?? null)
                || !$c['snapshots']
                || !is_array($c['pins'] ?? null)
                || !is_bool($c['history_truncated'] ?? null)
                || !is_int($c['omitted'] ?? null)
                || $c['omitted'] < 0
        )
            throw new StorageError('Invalid portable archive catalog');
        foreach ($c['snapshots'] as $old => $new) {
            Codec::checkId($old);
            Codec::checkId($new);
        }
        $db = openDatabase('lsm-o1', $this->archive, 0);
        $ids = self::chain($db, $c['head']);
        if (
            array_reverse($ids) !== array_values($c['snapshots'])
                || ($c['snapshots'][$c['source_head']] ?? null) !== $c['head']
                || count(array_unique($ids)) !== count($ids)
        )
            throw new StorageError('Archive lineage mismatch');
        $root = Codec::decode($this->archive->get(end($ids)));
        if (isset($root['history_truncated']) !== $c['history_truncated'])
            throw new StorageError('Archive boundary mismatch');
        self::pins($c['pins'], array_combine($ids, $ids));
        foreach ($ids as $snap) Integrity::check($db, true, $snap);
        return $c;
    }

    public function verify(): array {
        $lease = $this->archive->protect();
        try {
            return $this->validate($this->archive->head() ?? throw new StorageError('Empty archive'));
        } finally {
            $lease->release();
        }
    }

    /** New prefix only; caller excludes every other client until independent verification/cutover. */
    public function restore(S3Store $dest, string $approvedCatalog, bool $externallyIsolated): array {
        if (!$externallyIsolated)
            throw new StorageError('Requires isolated v8/v9 destination');
        self::security($this->archive, $dest);
        $lease = $this->archive->protect();
        try {
            if ($this->archive->head() !== $approvedCatalog) throw new Conflict('Archive approval mismatch');
            $c = $this->validate($approvedCatalog);
            $d = $dest->control();
            if (
                $d['head'] !== null
                    || $d['epoch'] !== 0
                    || $d['object_generation'] !== 1
                    || $d['writers']
                    || $d['readers']
                    || $d['owner'] !== null
                    || $d['pins']
                    || $d['queue']
                    || $d['receipts']
                    || $d['gc_intent'] !== null
            )
                throw new Conflict('Restore requires unused destination');
            return $dest->withWriter(function () use ($dest, $c, $approvedCatalog) {
                $src = openDatabase('lsm-o1', $this->archive, 0);
                $dst = openDatabase('lsm-o1', $dest, 0);
                $copy = self::remap(
                    $src,
                    $dst,
                    array_reverse(array_values($c['snapshots'])),
                    $c['history_truncated'],
                    fn ($raw) => self::emit($dest, $raw)
                );
                $pins = self::pins($c['pins'], $copy['map']);
                $dest->publishPortableReplica($copy['head'], $pins);
                return [
                    'catalog' => $approvedCatalog,
                    'source_to_destination' => array_map(fn ($id) => $copy['map'][$id], $c['snapshots']),
                    'pins' => $pins,
                    'cutover_performed' => false
                ] + $copy;
            });
        } finally {
            $lease->release();
        }
    }

    /** Read-only after an uncertain restore; never retries or clears writer registration. */
    public function reconcile(S3Store $dest, string $approvedCatalog): array {
        self::security($this->archive, $dest);
        $lease = $this->archive->protect();
        try {
            if ($this->archive->head() !== $approvedCatalog) throw new Conflict('Archive approval mismatch');
            $c = $this->validate($approvedCatalog);
            $d = $dest->control();
            if ($d['head'] === null) return ['status' => 'not_observed', 'retry_authorized' => false];
            if ($d['object_generation'] !== 1 || $d['epoch'] !== 0 || $d['gc_intent'] !== null)
                throw new Conflict('Destination changed after restore');
            $src = openDatabase('lsm-o1', $this->archive, 0);
            $dst = openDatabase('lsm-o1', $dest, 0);
            $copy = self::remap(
                $src,
                $dst,
                array_reverse(array_values($c['snapshots'])),
                $c['history_truncated'],
                function ($raw) use ($dest) {
                    $id = $dest->initialReplicaId($raw);
                    if ($dest->get($id) !== $raw) throw new StorageError('Replica mismatch');
                    return $id;
                }
            );
            if ($d['head'] !== $copy['head']
                || $d['pins'] !== self::pins($c['pins'], $copy['map'])
                || $dest->control()['revision'] !== $d['revision'])
                throw new Conflict('Replica publication mismatch or control changed');
            return [
                'status' => 'published_verified',
                'retry_authorized' => false,
                'head' => $copy['head'],
                'writer_registrations' => count($d['writers']),
                'cutover_performed' => false
            ];
        } finally {
            $lease->release();
        }
    }
}
