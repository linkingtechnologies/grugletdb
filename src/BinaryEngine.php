<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Original GrugletDB code; selective adaptations of SlateDB format/sst.rs
// block_byte_range and format/block.rs BlockBuilderV1::add, Block::encode.
// SlateDB copyright 2024 Chris Riccomini, Apache-2.0; see licenses/SlateDB-Apache-2.0.txt.
// Changed for authenticated GDB3/GDP1 objects and transient PHP offsets.
// Selective cache policy adaptation from JDBM3 DBCacheMRU.java,
// Copyright 2010 Cees De Groot, Alex Boisvert, Jan Kotek (Apache-2.0).
// See licenses/JDBM3-Apache-2.0.html. Changed to immutable verified byte slices,
// ordered PHP maps and shared byte/entry accounting; no dirty page writeback.
require_once __DIR__ . '/Bytes.php';

final class BinaryLsm implements PreparedEngine {
    private array $cache = [];
    private int $cacheBytes = 0;
    private array $offsetCache = [];
    private int $offsetBytes = 0;
    public array $metrics = [
        'block_reads' => 0,
        'cache_hits' => 0,
        'bloom_skips' => 0,
        'offset_hits' => 0,
        'offset_builds' => 0,
        'slice_hits' => 0,
        'slice_builds' => 0,
        'range_seeks' => 0,
        'cache_evictions' => 0
    ];

    public function __construct(
        private ObjectStore $store,
        private int $blockSize = 16384,
        private int $cacheLimit = 4194304,
        private int $packTarget = 0
    ) {
        if (
            $blockSize < 256
                || $cacheLimit < 0
                || $packTarget < 0
                || $packTarget > 1048576
                || ($packTarget !== 0 && $packTarget < $blockSize)
        )
            throw new \InvalidArgumentException('block/cache size');
    }

    public function packedWrites(): bool {
        return $this->packTarget > 0;
    }

    public function name(): string {
        return 'lsm-binary';
    }

    public function empty(): array {
        return ['runs' => []];
    }

    // JDBM3 DBCacheMRU.cacheGet/cachePut/purgeEntry: touch at the MRU
    // end, evict the LRU end. Adapted from Java linked entries to PHP ordered
    // maps; immutable verified bytes only, one shared payload/entry budget.
    private function cached(string $key): ?string {
        if (!isset($this->cache[$key])) return null;
        $v = $this->cache[$key];
        unset($this->cache[$key]);
        $this->cache[$key] = $v;
        return $v;
    }

    private function remember(string $key, string $v): void {
        $n = strlen($v);
        if ($n > $this->cacheLimit || $this->cacheLimit === 0) return;
        if (isset($this->cache[$key])) {
            $this->cacheBytes -= strlen($this->cache[$key]);
            unset($this->cache[$key]);
        }
        while ($this->cache && ($this->cacheBytes + $n > $this->cacheLimit || count($this->cache) >= 1024)) {
            $k = array_key_first($this->cache);
            $this->cacheBytes -= strlen($this->cache[$k]);
            unset($this->cache[$k]);
            $this->metrics['cache_evictions']++;
        }
        $this->cache[$key] = $v;
        $this->cacheBytes += $n;
    }

    private function block(string $id, ?array $range = null): string {
        $key = $range === null
            ? $id
            : $id . ':' . $range['offset'] . ':' . $range['length'] . ':' . $range['sha256'] . ':'
                . ($range['pack_size'] ?? '');
        $b = $this->cached($key);
        if ($b !== null) {
            $this->metrics['cache_hits']++;
            return $b;
        }
        $b = $range === null
            ? $this->store->get($id)
            : $this->store->verifiedRange(
                $id,
                $range['offset'],
                $range['length'],
                $range['sha256'],
                $range['pack_size'] ?? null
            );
        $this->metrics['block_reads']++;
        $this->remember($key, $b);
        return $b;
    }

    // SlateDB format/sst.rs block_byte_range(): an explicit encoded length
    // determines the byte interval. No unauthenticated partial read is used.
    private static function extractBlock(array $b, string $raw): string {
        if (!array_key_exists('offset', $b) && !array_key_exists('length', $b)) return $raw;
        $offset = $b['offset'] ?? null;
        $length = $b['length'] ?? null;
        if (
            !is_int($offset)
                || !is_int($length)
                || $offset < 4
                || $length < 4
                || substr($raw, 0, 4) !== 'GDP1'
                || $offset > strlen($raw)
                || $length > strlen($raw) - $offset
        )
            throw new StorageError('Invalid packed block range');
        if (isset($b['pack_size']) && $b['pack_size'] !== strlen($raw)) throw new StorageError('Packed size mismatch');
        $block = substr($raw, $offset, $length);
        if (isset($b['sha256']) && !hash_equals($b['sha256'], Codec::id($block)))
            throw new StorageError('Packed block digest mismatch');
        return $block;
    }

    private function readBlock(array $b, bool $cacheSlice = false): string {
        // Whole-pack authentication on the miss; distinct namespace from HTTP
        // range cache so full scans never substitute a partial network read.
        if (!isset($b['sha256'], $b['offset'], $b['length'])) return self::extractBlock($b, $this->block($b['id']));
        $key = 'slice:' . $b['id'] . ':' . $b['offset'] . ':' . $b['length'] . ':' . $b['sha256'] . ':'
            . ($b['pack_size'] ?? '');
        $raw = $this->cached($key);
        if ($raw !== null) {
            $this->metrics['slice_hits']++;
            return $raw;
        }
        $raw = self::extractBlock($b, $this->block($b['id']));
        $this->metrics['slice_builds']++;
        // Do not retain duplicate pack slices during remote whole-pack reads;
        // range-optimized remote point lookups have their existing cache.
        if ($cacheSlice && !$this->store instanceof VerifiedRangeStore) $this->remember($key, $raw);
        return $raw;
    }

    public function cacheBytes(): int {
        return $this->cacheBytes;
    }

    public function cacheEntries(): int {
        return count($this->cache);
    }

    // $h keeps the hash words of $key between calls, so a lookup hashes it once for all the runs it tests.
    private static function positions(string $key, int $length, ?array &$h = null): array {
        $h ??= Bytes::u32s(hash('sha256', $key, true), 0, 4);
        return array_map(static fn ($v) => $v % ($length * 8), $h);
    }

    private static function bloomAdd(string &$bits, string $key): void {
        foreach (self::positions($key, strlen($bits)) as $p) {
            $i = intdiv($p, 8);
            $bits[$i] = chr(ord($bits[$i]) | (1 << ($p % 8)));
        }
    }

    private static function bloomHas(string $bits, string $key, ?array &$h = null): bool {
        if (strlen($bits) < 8 || strlen($bits) > 1048576) throw new StorageError('Invalid bloom');
        foreach (self::positions($key, strlen($bits), $h) as $p)
            if (!(ord($bits[intdiv($p, 8)]) & (1 << ($p % 8)))) return false;
        return true;
    }

    private static function record(string $k, ?string $v): string {
        if (strlen($k) > 1048576 || ($v !== null && strlen($v) > 16777216)) throw new StorageError('Record size limit');
        return Bytes::putU32(strlen($k)) . Bytes::putU32($v === null ? 0xffffffff : strlen($v)) . $k . ($v ?? '');
    }

    private static function decodeAt(string $b, int $p): array {
        $n = strlen($b);
        if ($p < 4 || $p > $n || $n - $p < 8) throw new StorageError('Truncated header');
        $klen = Bytes::u32($b, $p);
        $vlen = Bytes::u32($b, $p + 4);
        $p += 8;
        $null = $vlen === 0xffffffff;
        $size = $klen + ($null ? 0 : $vlen);
        if ($klen > 1048576 || (!$null && $vlen > 16777216) || $size > $n - $p)
            throw new StorageError('Invalid record length');
        $k = substr($b, $p, $klen);
        $p += $klen;
        $v = $null ? null : substr($b, $p, $vlen);
        if (!$null) $p += $vlen;
        return [$k, $v, $p];
    }

    // The key of the record at $p, with the checks of decodeAt but without building the value.
    private static function keyAt(string $b, int $p): string {
        $n = strlen($b);
        if ($p < 4 || $n - $p < 8) throw new StorageError('Truncated header');
        $h = unpack('N2', $b, $p);
        $klen = $h[1];
        $vlen = $h[2];
        $p += 8;
        $null = $vlen === 0xffffffff;
        if ($klen > 1048576 || (!$null && $vlen > 16777216) || $klen + ($null ? 0 : $vlen) > $n - $p)
            throw new StorageError('Invalid record length');
        return substr($b, $p, $klen);
    }

    private static function decode(string $b): iterable {
        if (substr($b, 0, 4) !== 'GDB3') throw new StorageError('Block magic');
        $p = 4;
        $n = strlen($b);
        $prev = null;
        while ($p < $n) {
            [$k, $v, $p] = self::decodeAt($b, $p);
            if ($prev !== null && strcmp($prev, $k) >= 0) throw new StorageError('Unsorted block');
            $prev = $k;
            yield $k => $v;
        }
    }

    // Transient offset table adapted from SlateDB BlockBuilderV1::add and Block::encode.
    // Retains GDB3 on disk; 32-bit offsets accommodate oversized standalone records.
    private function offsets(array $b, string $raw): string {
        $id = $b['id'] . ':' . ($b['offset'] ?? 0) . ':' . ($b['length'] ?? strlen($raw));
        if (isset($this->offsetCache[$id])) {
            $this->metrics['offset_hits']++;
            $offsets = $this->offsetCache[$id];
            unset($this->offsetCache[$id]);
            $this->offsetCache[$id] = $offsets;
            return $offsets;
        }
        if (substr($raw, 0, 4) !== 'GDB3') throw new StorageError('Block magic');
        $p = 4;
        $prev = null;
        $offsets = '';
        while ($p < strlen($raw)) {
            $offsets .= Bytes::putU32($p);
            [$k,, $p] = self::decodeAt($raw, $p);
            if ($prev !== null && strcmp($prev, $k) >= 0) throw new StorageError('Unsorted block');
            $prev = $k;
        }
        $this->metrics['offset_builds']++;
        $n = strlen($offsets);
        if ($n <= 1048576) {
            while ($this->offsetCache && ($this->offsetBytes + $n > 1048576 || count($this->offsetCache) >= 1024)) {
                $old = array_key_first($this->offsetCache);
                $this->offsetBytes -= strlen($this->offsetCache[$old]);
                unset($this->offsetCache[$old]);
            }
            $this->offsetCache[$id] = $offsets;
            $this->offsetBytes += $n;
        }
        return $offsets;
    }

    private function seekBlock(array $b, string $key): array {
        $raw = isset($b['sha256'])
            && $this->store instanceof VerifiedRangeStore
            && $this->store->supportsVerifiedRanges()
            ? $this->block($b['id'], $b)
            : $this->readBlock($b, true);
        $offsets = $this->offsets($b, $raw);
        $i = self::lowerBound($raw, $offsets, $key);
        if ($i < intdiv(strlen($offsets), 4)) {
            [$k, $v] = self::decodeAt($raw, self::offsetAt($offsets, $i));
            if ($k === $key) return [true, $v];
        }
        return [false, null];
    }

    private static function offsetAt(string $offsets, int $i): int {
        return Bytes::u32($offsets, $i * 4);
    }

    private static function lowerBound(string $raw, string $offsets, string $key): int {
        $lo = 0;
        $hi = intdiv(strlen($offsets), 4);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $k = self::keyAt($raw, unpack('N', $offsets, $mid * 4)[1]);
            if (strcmp($k, $key) < 0) $lo = $mid + 1; else $hi = $mid;
        }
        return $lo;
    }

    private function build(iterable $entries, int $estimatedCount): ?array {
        $blocks = [];
        $buf = 'GDB3';
        $first = null;
        $last = null;
        $min = null;
        $max = null;
        $bits = str_repeat("\0", max(8, min(1048576, (int) ceil($estimatedCount * 1.25))));
        $count = 0;
        $pack = 'GDP1';
        $pending = [];
        $flushPack = function () use (&$pack, &$pending, &$blocks) {
            if (!$pending) return;
            if (count($pending) === 1) {
                $b = $pending[0];
                unset($b['offset'], $b['length'], $b['sha256']);
                $b['id'] = $this->store->put(substr($pack, 4));
                $blocks[] = $b;
            } else {
                $id = $this->store->put($pack);
                foreach ($pending as $b) {
                    $b['id'] = $id;
                    $b['pack_size'] = strlen($pack);
                    $blocks[] = $b;
                }
            }
            $pending = [];
            $pack = 'GDP1';
        };
        $flush = function () use (&$blocks, &$buf, &$first, &$last, &$pack, &$pending, $flushPack) {
            if ($first === null) return;
            $b = ['min' => bin2hex($first), 'max' => bin2hex($last)];
            // Large individual records and singleton packs retain the ordinary block format.
            if (!$this->packTarget || strlen($buf) + 4 > $this->packTarget) {
                $flushPack();
                $b['id'] = $this->store->put($buf);
                $blocks[] = $b;
            } else {
                if (strlen($pack) + strlen($buf) > $this->packTarget) $flushPack();
                $b['offset'] = strlen($pack);
                $b['length'] = strlen($buf);
                $b['sha256'] = Codec::id($buf);
                $pending[] = $b;
                $pack .= $buf;
            }
            $buf = 'GDB3';
            $first = null;
        };
        foreach ($entries as $k => $v) {
            $k = (string) $k; // PHP turns numeric-string array keys into ints
            if ($max !== null && strcmp($max, $k) >= 0) throw new StorageError('Unsorted run');
            $rec = self::record($k, $v);
            if ($first !== null && strlen($buf) + strlen($rec) > $this->blockSize) $flush();
            $first ??= $k;
            $last = $k;
            $min ??= $k;
            $max = $k;
            $buf .= $rec;
            self::bloomAdd($bits, $k);
            $count++;
        }
        $flush();
        $flushPack();
        return $count
            ? [
                'min' => bin2hex($min),
                'max' => bin2hex($max),
                'blocks' => $blocks,
                'bloom' => base64_encode($bits),
                'count' => $count
            ]
            : null;
    }

    public function prepare(array $writes): array {
        ksort($writes, SORT_STRING);
        $entries = (static function () use ($writes) {
            foreach ($writes as $k => $v) yield substr($k, 2) => $v;
        })();
        return $this->build($entries, count($writes)) ?? throw new StorageError('Empty run');
    }

    public function attach(array $state, array $run): array {
        array_unshift($state['runs'], $run);
        return $state;
    }

    public function apply(array $state, array $writes): array {
        return $writes ? $this->attach($state, $this->prepare($writes)) : $state;
    }

    // The decoded filter of a run, kept while its text is in use (the text is the key, so a changed filter is a new entry).
    private array $bloomCache = [];
    private int $bloomCacheBytes = 0;

    private function bloomBits(string $text): string {
        if (isset($this->bloomCache[$text])) return $this->bloomCache[$text];
        $bits = base64_decode($text, true);
        if ($bits === false) throw new StorageError('Invalid bloom');
        $n = strlen($bits);
        if ($n <= 4194304) {
            while ($this->bloomCache && ($this->bloomCacheBytes + $n > 16777216 || count($this->bloomCache) >= 256)) {
                $old = array_key_first($this->bloomCache);
                $this->bloomCacheBytes -= strlen($this->bloomCache[$old]);
                unset($this->bloomCache[$old]);
            }
            $this->bloomCache[$text] = $bits;
            $this->bloomCacheBytes += $n;
        }
        return $bits;
    }

    public function get(array $state, string $key): ?string {
        $hex = bin2hex($key);
        $words = null;
        foreach ($state['runs'] as $r) {
            if (strcmp($hex, $r['min']) < 0 || strcmp($hex, $r['max']) > 0) continue;
            if (!self::bloomHas($this->bloomBits($r['bloom']), $key, $words)) {
                $this->metrics['bloom_skips']++;
                continue;
            }
            $bs = $r['blocks'];
            $lo = 0;
            $hi = count($bs) - 1;
            while ($lo < $hi) {
                $m = intdiv($lo + $hi, 2);
                if (strcmp($hex, $bs[$m]['max']) <= 0) $hi = $m; else $lo = $m + 1;
            }
            $b = $bs[$lo];
            if (strcmp($hex, $b['min']) < 0 || strcmp($hex, $b['max']) > 0) continue;
            if ($this->packedWrites()) {
                [$found, $v] = $this->seekBlock($b, $key);
                if ($found) return $v;
            } else
                foreach (self::decode($this->readBlock($b)) as $k => $v) {
                    $c = strcmp($k, $key);
                    if ($c === 0) return $v;
                    if ($c > 0) break;
                }
        }
        return null;
    }

    private function run(array $r, ?string $lo = null, ?string $hi = null): \Generator {
        $a = $lo === null ? null : bin2hex($lo);
        $z = $hi === null ? null : bin2hex($hi);
        if (($a !== null && strcmp($r['max'], $a) < 0) || ($z !== null && strcmp($r['min'], $z) >= 0)) return;
        $blocks = $r['blocks'];
        $start = 0;
        $end = count($blocks);
        if ($a !== null) {
            while ($start < $end) {
                $m = intdiv($start + $end, 2);
                if (strcmp($blocks[$m]['max'], $a) < 0) $start = $m + 1; else $end = $m;
            }
        }
        for ($i = $start, $n = count($blocks); $i < $n; $i++) {
            $b = $blocks[$i];
            if ($z !== null && strcmp($b['min'], $z) >= 0) break;
            $raw = $this->readBlock($b, $this->packedWrites() && $a !== null && strcmp($b['min'], $a) < 0);
            if ($this->packedWrites() && $a !== null && strcmp($b['min'], $a) < 0) {
                $offsets = $this->offsets($b, $raw);
                $j = self::lowerBound($raw, $offsets, $lo);
                $this->metrics['range_seeks']++;
                for ($nRecords = intdiv(strlen($offsets), 4); $j < $nRecords; $j++) {
                    [$k, $v] = self::decodeAt($raw, self::offsetAt($offsets, $j));
                    if ($hi !== null && strcmp($k, $hi) >= 0) return;
                    yield $k => $v;
                }
            } else
                foreach (self::decode($raw) as $k => $v) {
                    if ($lo !== null && strcmp($k, $lo) < 0) continue;
                    if ($hi !== null && strcmp($k, $hi) >= 0) return;
                    yield $k => $v;
                }
        }
    }

    private function reverseRun(array $r, ?string $lo, ?string $hi): \Generator {
        $a = $lo === null ? null : bin2hex($lo);
        $z = $hi === null ? null : bin2hex($hi);
        if (($a !== null && strcmp($r['max'], $a) < 0) || ($z !== null && strcmp($r['min'], $z) >= 0)) return;
        $blocks = $r['blocks'];
        $start = 0;
        $end = count($blocks);
        if ($z !== null) {
            while ($start < $end) {
                $m = intdiv($start + $end, 2);
                if (strcmp($blocks[$m]['min'], $z) < 0) $start = $m + 1; else $end = $m;
            }
        } else $start = $end;
        for ($i = $start - 1; $i >= 0; $i--) {
            $b = $blocks[$i];
            if ($a !== null && strcmp($b['max'], $a) < 0) break;
            // Decode at most one block per run, preserving binary string keys.
            $raw = $this->readBlock($b, $this->packedWrites() && $z !== null && strcmp($b['max'], $z) >= 0);
            if ($this->packedWrites()) {
                $offsets = $this->offsets($b, $raw);
                $j = $hi === null ? intdiv(strlen($offsets), 4) : self::lowerBound($raw, $offsets, $hi);
                $this->metrics['range_seeks']++;
                for (--$j; $j >= 0; $j--) {
                    [$k, $v] = self::decodeAt($raw, self::offsetAt($offsets, $j));
                    if ($lo !== null && strcmp($k, $lo) < 0) return;
                    yield $k => $v;
                }
                continue;
            }
            $entries = [];
            foreach (self::decode($raw) as $k => $v) $entries[] = [$k, $v];
            for ($j = count($entries) - 1; $j >= 0; $j--) {
                [$k, $v] = $entries[$j];
                if ($hi !== null && strcmp($k, $hi) >= 0) continue;
                if ($lo !== null && strcmp($k, $lo) < 0) return;
                yield $k => $v;
            }
        }
    }

    public function rows(array $state): iterable {
        yield from $this->range($state, null, null);
    }

    public function range(array $state, ?string $lo, ?string $hi, bool $reverse = false): iterable {
        yield from $this->mergeRange($state, $lo, $hi, $reverse, false);
    }

    private function mergeRange(
        array $state,
        ?string $lo,
        ?string $hi,
        bool $reverse,
        bool $keepTombstones
    ): iterable {
        $its = [];
        foreach ($state['runs'] as $i => $r) {
            $g = $reverse ? $this->reverseRun($r, $lo, $hi) : $this->run($r, $lo, $hi);
            if ($g->valid()) $its[$i] = $g;
        }
        if (count($its) === 1) {
            // A single run has no duplicates to reconcile.
            $g = reset($its);
            foreach ($g as $k => $v) if ($v !== null || $keepTombstones) yield (string) $k => $v;
            return;
        }
        while ($its) {
            $min = null;
            $winner = null;
            foreach ($its as $i => $g) {
                $k = (string) $g->key();
                if ($min === null || strcmp($k, $min) * ($reverse ? -1 : 1) < 0) {
                    $min = $k;
                    $winner = $i;
                }
            }
            $v = $its[$winner]->current();
            foreach ($its as $i => $g) {
                if ((string) $g->key() === $min) {
                    $g->next();
                    if (!$g->valid()) unset($its[$i]);
                }
            }
            if ($v !== null || $keepTombstones) yield $min => $v;
        }
    }

    public function compact(array $state): array {
        $r = $this->build($this->rows($state), array_sum(array_column($state['runs'], 'count')));
        return ['runs' => $r === null ? [] : [$r]];
    }

    /** Rebuild one run from an authoritative ordered stream of live records. */
    public function rebuildLive(iterable $entries, int $expected): array {
        if ($expected < 0) throw new \InvalidArgumentException('Negative record count');
        $count = 0;
        $live = (static function () use ($entries, &$count) {
            foreach ($entries as $k => $v) {
                if (!is_string($v)) throw new StorageError('Expected live record');
                $count++;
                yield $k => $v;
            }
        })();
        $r = $this->build($live, $expected);
        if ($count !== $expected) throw new StorageError('Rebuild record count mismatch');
        return ['runs' => $r === null ? [] : [$r]];
    }

    // A partial merge must keep deletion markers unless it includes the oldest run.
    public function compactSlice(array $state, int $offset, int $length): array {
        if ($offset < 0 || $length < 2 || $offset + $length > count($state['runs']))
            throw new \InvalidArgumentException('Compaction slice');
        $slice = ['runs' => array_slice($state['runs'], $offset, $length)];
        $r = $this->build(
            $this->mergeRange($slice, null, null, false, $offset + $length < count($state['runs'])),
            array_sum(array_column($slice['runs'], 'count'))
        );
        return [
            'runs' => array_merge(
                array_slice($state['runs'], 0, $offset),
                $r === null ? [] : [$r],
                array_slice($state['runs'], $offset + $length)
            )
        ];
    }

    // Verify every physical record (including shadowed values and tombstones),
    // bypassing the decrypted cache. Directory bounds and Bloom filters must
    // agree with decoded keys, otherwise point/range queries can silently miss data.
    public function verifyState(array $state): array {
        if (!is_array($state['runs'] ?? null) || !array_is_list($state['runs']))
            throw new StorageError('Invalid run list');
        $runs = 0;
        $blocks = 0;
        $records = 0;
        $tombstones = 0;
        foreach ($state['runs'] as $r) {
            if (
                !is_array($r)
                    || !is_array($r['blocks'] ?? null)
                    || !array_is_list($r['blocks'])
                    || !$r['blocks']
                    || !is_int($r['count'] ?? null)
                    || $r['count'] < 1
                    || !is_string($r['bloom'] ?? null)
            )
                throw new StorageError('Invalid run descriptor');
            $bits = base64_decode($r['bloom'], true);
            if ($bits === false || strlen($bits) < 8 || strlen($bits) > 1048576)
                throw new StorageError('Invalid bloom');
            $first = null;
            $last = null;
            $count = 0;
            $packId = null;
            $packRaw = null;
            $packEnd = 0;
            $seenPacks = [];
            foreach ($r['blocks'] as $b) {
                if (!is_array($b) || !is_string($b['id'] ?? null)) throw new StorageError('Invalid block descriptor');
                Codec::checkId($b['id']);
                $blockFirst = null;
                $blockLast = null;
                $packed = array_key_exists('offset', $b) || array_key_exists('length', $b);
                if (!$packed || $packId !== $b['id']) {
                    if ($packId !== null && $packEnd !== strlen($packRaw))
                        throw new StorageError('Packed block coverage mismatch');
                    $packId = null;
                    $packRaw = null;
                    $packEnd = 0;
                }
                if ($packed) {
                    if ($packId === null) {
                        if (isset($seenPacks[$b['id']])) throw new StorageError('Noncontiguous pack');
                        $seenPacks[$b['id']] = true;
                        $packId = $b['id'];
                        $packRaw = $this->store->get($packId);
                        $packEnd = 4;
                    }
                    $raw = self::extractBlock($b, $packRaw);
                    if ($b['offset'] !== $packEnd) throw new StorageError('Packed block coverage mismatch');
                    $packEnd += $b['length'];
                } else $raw = $this->store->get($b['id']);
                foreach (self::decode($raw) as $k => $v) {
                    if ($last !== null && strcmp($last, $k) >= 0)
                        throw new StorageError('Overlapping or unsorted blocks');
                    if (!self::bloomHas($bits, $k)) throw new StorageError('Bloom false negative');
                    $first ??= $k;
                    $blockFirst ??= $k;
                    $blockLast = $last = $k;
                    $count++;
                    if ($v === null) $tombstones++;
                }
                if (
                    $blockFirst === null
                        || ($b['min'] ?? null) !== bin2hex($blockFirst)
                        || ($b['max'] ?? null) !== bin2hex($blockLast)
                )
                    throw new StorageError('Block bounds mismatch');
                $blocks++;
            }
            if ($packId !== null && $packEnd !== strlen($packRaw))
                throw new StorageError('Packed block coverage mismatch');
            if (
                $count !== $r['count']
                    || ($r['min'] ?? null) !== bin2hex($first)
                    || ($r['max'] ?? null) !== bin2hex($last)
            )
                throw new StorageError('Run bounds/count mismatch');
            $records += $count;
            $runs++;
        }
        return compact('runs', 'blocks', 'records', 'tombstones');
    }

    public function objects(array $state): iterable {
        yield from ManifestMetadata::objects($state);
    }
}

// Legacy PHP type names; native declarations above are authoritative.
