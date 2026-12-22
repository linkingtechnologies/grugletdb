<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original content-addressed descriptor format. Reference traversal adapted from
// SlateDB manifest/mod.rs LsmTreeState::sst_views / ManifestCore::all_sst_views (Apache-2.0;
// copyright 2024 Chris Riccomini; see licenses/SlateDB-Apache-2.0.txt).
require_once __DIR__ . '/RunDescriptor.php';

final class ManifestMetadata {
    private array $cache = [];
    private int $bytes = 0;
    private ?array $verified = null;
    public array $metrics = ['descriptor_reads' => 0, 'descriptor_hits' => 0, 'descriptor_puts' => 0];

    public function __construct(
        private ObjectStore $store,
        private int $limit = 4194304,
        private ?\Closure $reader = null
    ) {}

    private function readObject(string $id): string {
        return $this->reader !== null ? ($this->reader)($id) : $this->store->get($id);
    }

    public function clear(): void {
        $this->cache = [];
        $this->bytes = 0;
    }

    // Fresh reads inside $work verify each immutable descriptor once, not once per manifest.
    public function verifyingOnce(callable $work): mixed {
        $this->verified = [];
        try {
            return $work();
        } finally {
            $this->verified = null;
        }
    }

    private function descriptor(string $id, bool $fresh = false): array {
        Codec::checkId($id);
        if ($fresh && isset($this->verified[$id])) return $this->verified[$id];
        if (!$fresh && isset($this->cache[$id])) {
            $this->metrics['descriptor_hits']++;
            $entry = $this->cache[$id];
            unset($this->cache[$id]);
            $this->cache[$id] = $entry;
            return $entry[0];
        }
        $raw = $this->readObject($id);
        $this->metrics['descriptor_reads']++;
        $doc = Codec::decode($raw);
        $r = $doc['run'] ?? null;
        if (($doc['format'] ?? null) !== 'grugletdb-run-v1' || !is_array($r))
            throw new StorageError('Invalid immutable run descriptor');
        RunDescriptor::fromArray($r, true);
        $r['_ref'] = $id;
        if ($fresh && $this->verified !== null) $this->verified[$id] = $r;
        // Bound by encoded size and entry count; decoded PHP arrays can occupy more.
        $n = strlen($raw);
        if (!$fresh && $n <= $this->limit) {
            while ($this->cache && ($this->bytes + $n > $this->limit || count($this->cache) >= 256)) {
                $old = array_key_first($this->cache);
                $this->bytes -= $this->cache[$old][1];
                unset($this->cache[$old]);
            }
            $this->cache[$id] = [$r, $n];
            $this->bytes += $n;
        }
        return $r;
    }

    public const FORMAT = 4;

    public function read(string $id, string $engine, bool $fresh = false): array {
        return $this->decodeManifest(Codec::decode($this->readObject($id)), $engine, $fresh);
    }

    /** Validate and expand an already identity-checked manifest from this store. */
    public function decodeManifest(array $m, string $engine, bool $fresh = false): array {
        if (($m['format'] ?? null) !== self::FORMAT) throw new StorageError('Invalid or incompatible manifest format');
        if (($m['sql_index_format'] ?? null) !== 'O1' || $engine !== 'lsm-binary')
            throw new StorageError('Invalid O1 manifest');
        if (!is_array($m['state'] ?? null) || !array_key_exists('parent', $m))
            throw new StorageError('Invalid manifest format');
        if ($m['parent'] !== null) {
            if (!is_string($m['parent'])) throw new StorageError('Invalid parent identifier');
            Codec::checkId($m['parent']);
        }
        if (array_key_exists('history_truncated', $m) && ($m['history_truncated'] !== true || $m['parent'] !== null))
            throw new StorageError('Invalid history boundary');
        if (($m['engine'] ?? null) !== $engine) throw new StorageError('Engine mismatch');
        $refs = $m['state']['run_refs'] ?? null;
        if (!is_array($refs) || !array_is_list($refs) || array_keys($m['state']) !== ['run_refs'])
            throw new StorageError('Invalid manifest run references');
        $runs = [];
        foreach ($refs as $ref) {
            if (!is_string($ref)) throw new StorageError('Invalid run reference');
            $runs[] = $this->descriptor($ref, $fresh);
        }
        $m['state'] = ['runs' => $runs];
        return $m;
    }

    /** Store each new run descriptor as an immutable object and return the manifest state. */
    public function pack(array $state): array {
        $refs = [];
        foreach ($state['runs'] as $r) {
            if (isset($r['_ref'])) {
                $id = $r['_ref'];
                if ($this->descriptor($id) !== $r) throw new StorageError('Modified immutable run descriptor');
            } else {
                $id = $this->store->put(Codec::encode(['format' => 'grugletdb-run-v1', 'run' => $r]));
                $this->metrics['descriptor_puts']++;
            }
            $refs[] = $id;
        }
        return ['run_refs' => $refs];
    }
    // Adaptation of SlateDB's nested SST-view traversal: enumerate each run's
    // block objects and the immutable metadata object owning their directory.
    public static function objects(array $state): iterable {
        foreach ($state['runs'] as $run) {
            $last = null;
            foreach ($run['blocks'] as $block) {
                if ($block['id'] !== $last) yield $block['id'];
                $last = $block['id'];
            }
            if (isset($run['_ref'])) yield $run['_ref'];
        }
    }

    public static function sameRuns(array $a, array $b): bool {
        if ($a === $b) return true;
        if (count($a) !== count($b)) return false;
        foreach ($a as $i => $r) {
            $s = $b[$i];
            unset($r['_ref'], $s['_ref']);
            if ($r !== $s) return false;
        }
        return true;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
