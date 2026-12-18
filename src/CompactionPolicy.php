<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: Apache-2.0
// Original algorithm copyright 2024 Chris Riccomini; modified for GrugletDB.
// Adapted from SlateDB size_tiered_compaction.rs, build_compactable_run(),
// revision b44a85cc22bf225d88758d58f38b81c1eead94b6. See reference/slatedb.
// PHP adaptation: record counts approximate sizes; no distributed scheduler.
final class CompactionPolicy {
    public static function candidates(array $runs, int $start, int $max = 32, int $ratio = 4): int {
        $n = 0;
        $minimum = null;
        for ($i = $start; $i < count($runs); $i++) {
            if ($n >= $max) break;
            $size = $runs[$i]['count'];
            if ($minimum !== null && $size > $minimum * $ratio) break;
            $minimum = $minimum === null ? $size : min($minimum, $size);
            $n++;
        }
        return $n;
    }

    // Preserve recency order. Prefer the first group of >=4 similarly sized
    // adjacent runs; fall back to a full merge to bound run count.
    public static function select(array $runs): array {
        for ($i = 0; $i <= count($runs) - 4; $i++) {
            $n = self::candidates($runs, $i);
            if ($n >= 4) return [$i, $n];
        }
        return [0, count($runs)];
    }

    // SlateDB pick_next_compaction consolidation fallback: cap the source
    // count by the reduction still needed. Local adaptation: retain the
    // newest-first consecutive layout, with a low watermark at half the
    // trigger threshold. Do not rewrite the entire dissimilar tail at once.
    public static function selectAdaptive(array $runs, int $threshold, int $max = 32): array {
        $count = count($runs);
        if ($threshold < 8 || $max < 2 || $count < $threshold)
            throw new \InvalidArgumentException('Adaptive compaction threshold');
        for ($i = 0; $i <= $count - 4; $i++) {
            $n = self::candidates($runs, $i, $max);
            if ($n >= 4) return [$i, $n];
        }
        $target = max(2, intdiv($threshold, 2));
        return [0, min($max, $count - $target + 1)];
    }

    // Original local byte-budget policy. Prefer a similar-size consecutive tier
    // within budget, then a bounded newest prefix. If even two newest runs
    // cannot fit, choose the cheapest adjacent pair (soft budget, progress).
    public static function selectBytes(array $sizes, int $threshold, int $budget, int $max = 32): array {
        $count = count($sizes);
        if (!array_is_list($sizes) || $threshold < 8 || $count < $threshold || $max < 2 || $budget < 1)
            throw new \InvalidArgumentException('Byte compaction policy');
        foreach ($sizes as $size) if (!is_int($size) || $size < 1) throw new \InvalidArgumentException('Run byte size');
        for ($i = 0; $i <= $count - 4; $i++) {
            $sum = 0;
            $min = PHP_INT_MAX;
            $n = 0;
            for ($j = $i; $j < $count && $n < $max; $j++) {
                $size = $sizes[$j];
                if ($size > $budget - $sum || ($n && $size / 4 > $min)) break;
                $sum += $size;
                $min = min($min, $size);
                $n++;
            }
            if ($n >= 4) return [$i, $n];
        }
        $target = min($max, $count - max(2, intdiv($threshold, 2)) + 1);
        $sum = 0;
        $n = 0;
        while ($n < $target && $sizes[$n] <= $budget - $sum) {
            $sum += $sizes[$n];
            $n++;
        }
        if ($n >= 2) return [0, $n];
        $best = 0;
        $cost = $sizes[0] + $sizes[1];
        for ($i = 1; $i < $count - 1; $i++) {
            $candidate = $sizes[$i] + $sizes[$i + 1];
            if ($candidate < $cost) {
                $best = $i;
                $cost = $candidate;
            }
        }
        return [$best, 2];
    }
}

// Legacy PHP type names; native declarations above are authoritative.
