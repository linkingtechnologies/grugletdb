<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

use GrugletDB\{Transaction, Codec};

// SPDX-License-Identifier: LGPL-3.0-only
// Selective translation of SQLite 3.40.1 analyze.c statPush/statGet:
// sorted prefix change counting and rounded mean rows per distinct prefix.
// Original public-domain source: reference/sqlite/src/analyze.c.
trait PlannerStatistics {
    private function analyzeTable(Transaction $t, string $name): Result {
        $schema = $this->schema($t, $name);
        $rows = 0;
        $work = 0;
        $stats = [];
        foreach ($this->rawRows($t, $schema) as $_) {
            if (++$work > 2000000) throw new SqlError('ANALYZE scan budget exceeded');
            ++$rows;
        }
        if (count($schema['indexes'] ?? []) > 128) throw new SqlError('ANALYZE index budget exceeded');
        foreach ($schema['indexes'] ?? [] as $idx) {
            $width = count($idx['cols']);
            $distinct = array_fill(0, $width, 0);
            $previous = null;
            $n = 0;
            $prefix = $this->indexPrefix($idx);
            foreach ($t->range($prefix, self::prefixEnd($prefix)) as $key => $raw) {
                if (++$work > 2000000) throw new SqlError('ANALYZE scan budget exceeded');
                $parts = explode(':', substr($key, strlen($prefix)));
                $suffix = array_pop($parts);
                if (count($parts) !== $width || strlen($suffix) !== 16)
                    throw new SqlError('Invalid index entry during ANALYZE');
                if ($raw !== '' && count(Values::decodeRow($raw)) !== $width)
                    throw new SqlError('Invalid covering payload during ANALYZE');
                $first = 0;
                if ($previous !== null) while ($first < $width && $parts[$first] === $previous[$first])++ $first;
                for ($i = $first; $i < $width; ++$i)++ $distinct[$i];
                $previous = $parts;
                ++$n;
            }
            if ($n !== $rows) throw new SqlError('Index row count mismatch during ANALYZE');
            $mean = [];
            foreach ($distinct as $d) {
                $v = $d === 0 ? 0 : intdiv($n + $d - 1, $d);
                if ($v === 2 && $n * 10 <= $d * 11) $v = 1;
                $mean[] = $v;
            }
            $stats[$idx['id']] = ['distinct' => $distinct, 'mean' => $mean];
        }
        $schema['planner_stats'] = ['version' => 1, 'rows' => $rows, 'indexes' => $stats];
        $t->put(self::schemaKey($name), Codec::encode($schema));
        return new Result();
    }

    // Advisory only. A stale or malformed estimate may never change row matching.
    private function estimatedPrefix(array $schema, array $idx, int $n): ?int {
        $stats = $schema['planner_stats'] ?? null;
        if (
            !is_array($stats)
                || ($stats['version'] ?? null) !== 1
                || !is_int($stats['rows'] ?? null)
                || $stats['rows'] < 0
                || $stats['rows'] > 2000000
                || !is_array($stats['indexes'] ?? null)
        )
            return null;
        $entry = $stats['indexes'][$idx['id']] ?? null;
        if (!is_array($entry) || !is_array($entry['mean'] ?? null)) return null;
        $v = $entry['mean'][$n - 1] ?? null;
        return is_int($v) && $v >= 0 && $v <= $stats['rows'] ? max(1, $v) : null;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
