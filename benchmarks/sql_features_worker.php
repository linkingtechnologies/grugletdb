<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Timing worker of benchmarks/sql_features.py: reads {"setup": [sql...], "queries": [{"name", "sql", "repeat"}...]}
// on stdin and prints the median milliseconds of each query. The store is :memory: or the directory argument.
require __DIR__ . '/../src/GrugletDB.php';

$dir = $argv[1] ?? '';
$store = $dir !== '' ? new GrugletDB\LocalStore($dir, durable: false) : new GrugletDB\MemoryStore();
$db = GrugletDB\openSql($store, 'lsm-o1', 8, 16, 4);
$job = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);

$start = hrtime(true);
$db->beginTransaction();
foreach ($job['setup'] as $sql) $db->execute($sql);
$db->commit();
$out = ['setup_ms' => (hrtime(true) - $start) / 1e6, 'queries' => []];
foreach ($job['queries'] as $q) {
    $times = [];
    $rows = null;
    for ($round = 0; $round < (($q['once'] ?? false) ? 1 : 3); $round++) {
        $t = hrtime(true);
        for ($i = 0; $i < ($q['repeat'] ?? 1); $i++) {
            $sql = str_replace('%i', (string) $i, $q['sql']);
            $r = $db->execute($sql);
        }
        $times[] = (hrtime(true) - $t) / 1e6;
        $rows ??= count($r->rows) . ':' . $r->affected;
    }
    sort($times);
    $out['queries'][$q['name']] = ['ms' => $times[intdiv(count($times), 2)], 'rows' => $rows];
}
$out['peak_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
echo json_encode($out, JSON_THROW_ON_ERROR), "\n";
