<?php

declare(strict_types=1);

// SPDX-License-Identifier: LGPL-3.0-only
// Worker of benchmarks/profiles.py. The storage profiles below exist only to measure what each feature
// contributes; applications have the engines of openDatabase() and nothing else.

$source = getenv('GDB_SRC') ?: __DIR__ . '/../src';
require $source . '/GrugletDB.php';

use GrugletDB\{BinaryLsm, Database, LocalStore, Sql\Connection};
use function GrugletDB\openDatabase;

[, $action, $profile, $directory, $plan] = $argv;
$work = json_decode(file_get_contents($plan), true, 512, JSON_THROW_ON_ERROR);

function open(string $profile, string $directory): array {
    $store = new LocalStore($directory, ...($profile === 'o1-group'
        ? ['compactionByteBudget' => 0, 'adaptiveLocalGroup' => false] : []));
    $ordered = static fn (int $pack, bool $group) => new Database(
        $store, $store, new BinaryLsm($store, packTarget: $pack), 32, $group, 256, 64
    );
    $database = match ($profile) {
        'unpacked' => openDatabase('lsm-o1', $store, 32, 256, 64),
        'packed' => openDatabase('lsm-o1', $store, 32, 256, 64),
        'o1-unpacked' => $ordered(0, false),
        'o1-packed' => $ordered(262144, false),
        'o1-group', 'o1' => $profile === 'o1' ? openDatabase('lsm-o1', $store, 32, 256, 64) : $ordered(262144, true),
    };
    return [$store, $database, new Connection($database)];
}

function peakKib(): ?int {
    $status = @file_get_contents('/proc/self/status');
    return $status !== false && preg_match('/VmHWM:\s+(\d+)/', $status, $m) ? (int) $m[1] : null;
}

function counters(LocalStore $store, Database $database): array {
    return $store->syncMetrics
        + array_intersect_key($store->ioMetrics, array_flip(['temp_bytes_written', 'objects_published']))
        + array_intersect_key($database->engine->metrics, array_flip(['block_reads', 'cache_hits', 'bloom_skips', 'range_seeks']))
        + array_intersect_key($database->compactionMetrics, array_flip(['published', 'planned_input_bytes']));
}

function delta(array $after, array $before): array {
    foreach ($after as $k => $v) $after[$k] = $v - $before[$k];
    return $after;
}

// Rows of a query without ORDER BY are compared as a set.
function canonical(array $rows, bool $ordered): string {
    $lines = array_map(static fn (array $r) => implode('|', array_map(
        static fn ($v) => $v === null ? '~' : (string) $v, $r)), $rows);
    if (!$ordered) sort($lines, SORT_STRING);
    return implode("\n", $lines) . "\n";
}

if ($action === 'load') {
    [$store, $database, $db] = open($profile, $directory);
    foreach ($work['schema'] as $sql) $db->execute($sql);
    $insert = $db->prepare($work['insert']);
    $before = counters($store, $database);
    $start = hrtime(true);
    foreach (array_chunk($work['rows'], 100) as $batch) {
        $db->beginTransaction();
        foreach ($batch as $row) $insert->execute($row);
        $db->commit();
    }
    echo json_encode([
        'seconds' => (hrtime(true) - $start) / 1e9,
        'counters' => delta(counters($store, $database), $before),
        'peak_kib' => peakKib(),
    ]);
} elseif ($action === 'run') {
    $start = hrtime(true);
    [$store, $database, $db] = open($profile, $directory);
    $first = $db->query($work['first'][0], $work['first'][1])->rows;
    $open = (hrtime(true) - $start) / 1e6;
    $classes = [];
    foreach ($work['classes'] as $class) {
        $before = counters($store, $database);
        $latencies = [];
        $digest = hash_init('sha256');
        foreach ($class['statements'] as $params) {
            $at = hrtime(true);
            $result = $db->execute($class['sql'], $params);
            $latencies[] = (hrtime(true) - $at) / 1e6;
            hash_update($digest, $class['write']
                ? $db->changes() . "\n" : canonical($result->rows, $class['ordered']));
        }
        $classes[$class['name']] = [
            'latencies_ms' => $latencies,
            'digest' => hash_final($digest),
            'counters' => delta(counters($store, $database), $before),
        ];
    }
    echo json_encode([
        'first_query_ms' => $open,
        'first_digest' => hash('sha256', canonical($first, false)),
        'classes' => $classes,
        'peak_kib' => peakKib(),
    ]);
} elseif ($action === 'worker') {
    [$store, $database, $db] = open($profile, $directory);
    [$barrier, $worker, $phase] = [$argv[5], (int) $argv[6], $argv[7]];
    echo "READY\n";
    fflush(STDOUT);
    while (!file_exists($barrier)) {
        clearstatcache(true, $barrier);
        usleep(1000);
    }
    $latencies = [];
    $start = hrtime(true);
    foreach ($work[$phase][$worker] as [$sql, $params]) {
        $at = hrtime(true);
        $db->execute($sql, $params);
        $latencies[] = (hrtime(true) - $at) / 1e6;
    }
    echo json_encode([
        'latencies_ms' => $latencies,
        'seconds' => (hrtime(true) - $start) / 1e9,
        'conflicts' => $database->transactionMetrics['conflicts'],
        'peak_kib' => peakKib(),
        'counters' => counters($store, $database),
    ]);
} elseif ($action === 'verify') {
    [, , $db] = open($profile, $directory);
    echo json_encode(['digest' => hash('sha256', canonical($db->query($work['verify'])->rows, true))]);
} else throw new InvalidArgumentException('unknown action');
