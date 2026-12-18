<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

// SPDX-License-Identifier: LGPL-3.0-only
// Bounded stable max-heap: root is the worst retained row.
final class TopN {
    private array $heap = [];
    private int $bytes = 0;
    private int $ordinal = 0;

    public function __construct(private int $capacity, private array $orders) {}

    private function compare(array $a, array $b): int {
        foreach ($this->orders as $i => $o) {
            $c = Values::compare($a[1][$i], $b[1][$i]);
            if ($c !== 0) return $c * $o[2];
        }
        return $a[2] <=> $b[2];
    }

    public function add(array $row, array $keys, int $bytes): void {
        $entry = [$row, $keys, $this->ordinal++, $bytes];
        $n = count($this->heap);
        if ($n === $this->capacity) {
            if ($this->compare($entry, $this->heap[0]) >= 0) return;
            $this->bytes += $bytes - $this->heap[0][3];
            $this->heap[0] = $entry;
            $i = 0;
            while (($l = 2 * $i + 1) < $n) {
                $r = $l + 1;
                $worst = $r < $n && $this->compare($this->heap[$r], $this->heap[$l]) > 0 ? $r : $l;
                if ($this->compare($this->heap[$i], $this->heap[$worst]) >= 0) break;
                [$this->heap[$i], $this->heap[$worst]] = [$this->heap[$worst], $this->heap[$i]];
                $i = $worst;
            }
        } else {
            $this->bytes += $bytes;
            $this->heap[] = $entry;
            $i = $n;
            while ($i > 0) {
                $p = intdiv($i - 1, 2);
                if ($this->compare($this->heap[$p], $this->heap[$i]) >= 0) break;
                [$this->heap[$i], $this->heap[$p]] = [$this->heap[$p], $this->heap[$i]];
                $i = $p;
            }
        }
        if ($this->bytes > 33554432) throw new SqlError('SELECT result memory budget');
    }

    public function sorted(): array {
        usort($this->heap, fn ($a, $b) => $this->compare($a, $b));
        return $this->heap;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
