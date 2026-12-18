<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// The GrugletDB side of benchmarks/application.py. Reads one JSON job on stdin, writes one JSON answer.
require __DIR__ . '/../src/GrugletDB.php';

use GrugletDB\{Conflict, LocalStore};
use GrugletDB\Sql\SqlError;

$job = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$store = new LocalStore($job['store']);
$db = GrugletDB\openSql($store, 'lsm-o1', 32, 20, 8);
$syncs = static fn (): int => array_sum($store->syncMetrics);
$peak = static fn (): float => round(memory_get_peak_usage(true) / 1048576, 1);
$reply = static function (array $out): void { echo json_encode($out, JSON_THROW_ON_ERROR), "\n"; };

if ($job['action'] === 'load') {
    // One [table, row] per line, in transactions of 1000 rows.
    $start = hrtime(true);
    foreach ($job['schema'] as $sql) $db->execute($sql);
    $file = fopen($job['rows'], 'r');
    $statements = [];
    $pending = 0;
    while (($line = fgets($file)) !== false) {
        [$table, $row] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if ($pending === 0) $db->beginTransaction();
        $statements[$table] ??= $db->prepare("INSERT INTO $table VALUES(" . implode(',', array_fill(0, count($row), '?')) . ')');
        $statements[$table]->execute($row);
        if (++$pending === 1000) {
            $db->commit();
            $pending = 0;
        }
    }
    if ($pending) $db->commit();
    fclose($file);
    foreach ($job['indexes'] as $sql) $db->execute($sql);
    $reply(['seconds' => (hrtime(true) - $start) / 1e9, 'peak_mb' => $peak(), 'syncs' => $syncs()]);
} elseif ($job['action'] === 'query') {
    $times = [];
    $spent = hrtime(true);
    try {
        do {
            $t = hrtime(true);
            $result = $db->execute($job['sql']);
            $times[] = (hrtime(true) - $t) / 1e6;
        } while (count($times) < $job['repeat'] && (hrtime(true) - $spent) / 1e9 < $job['seconds']);
    } catch (SqlError $e) {
        $reply(['error' => $e->getMessage()]);
        exit;
    }
    $rows = $result->rows;
    // The canonical text of digest() in application.py.
    $lines = array_map(static fn ($row) => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $rows);
    sort($lines, SORT_STRING);
    $reply(['ms' => $times, 'count' => count($rows), 'peak_mb' => $peak(), 'plan' => $result->plan,
        'digest' => hash('sha256', implode("\n", $lines))]);
} elseif ($job['action'] === 'write') {
    $before = $syncs();
    $t = hrtime(true);
    $db->beginTransaction();
    $statement = $db->prepare($job['sql']);
    foreach ($job['params'] as $p) $statement->execute($p);
    $db->commit();
    $reply(['ms' => (hrtime(true) - $t) / 1e6, 'syncs' => $syncs() - $before, 'peak_mb' => $peak()]);
} else {
    // The statements and the random choices mirror operation() in application.py.
    [$n, $client] = [$job['rows'], $job['client']];
    mt_srand($client);
    while (!is_file($job['barrier'])) {
        usleep(5000);
        clearstatcache();
    }
    $end = hrtime(true) + $job['seconds'] * 1e9;
    $times = [];
    $conflicts = 0;
    for ($sequence = 1; hrtime(true) < $end; $sequence++) {
        $kind = mt_rand(0, 9);
        $t = hrtime(true);
        if ($kind < 2) {
            $id = mt_rand(1, $n);
            $attempts = 0;
            $db->transaction(function ($db) use ($client, $sequence, $id, &$attempts) {
                $attempts++;
                $db->execute('INSERT INTO movimenti VALUES(?, ?, ?, ?)',
                    [20000000 + $client * 1000000 + $sequence, "client $client", 'CUCINA', '2024-03-12 09:00:00']);
                $db->execute('UPDATE volontari SET servizio = ? WHERE id = ?', ['CUCINA', $id]);
            }, 10000);
            $conflicts += $attempts - 1;
        } elseif ($kind < 6) {
            $db->execute('SELECT id, cognome, nome FROM volontari WHERE codicefiscale = ?',
                [sprintf('CF%07d', mt_rand(0, max(1, intdiv($n * 2, 3)) - 1))]);
        } elseif ($kind < 8) {
            $db->execute('SELECT id, risorsa, a FROM movimenti ORDER BY dataora DESC, id DESC LIMIT 20');
        } else {
            $db->execute('SELECT COUNT(*) FROM volontari WHERE organizzazione = ?',
                [sprintf('Organizzazione %03d', mt_rand(0, max(5, intdiv($n, 500)) - 1))]);
        }
        $times[] = (hrtime(true) - $t) / 1e6;
    }
    $reply(['ms' => $times, 'conflicts' => $conflicts, 'peak_mb' => $peak()]);
}
